<?php

declare(strict_types=1);

namespace Tests\Unit\Forms;

use Flex\Forms\ContactPermits;
use Flex\Forms\Data\ContactInput;
use Flex\Forms\Data\FormsOptions;
use Flex\Forms\Exceptions\FormException;
use Flex\Forms\FormsModule;
use Flex\Forms\PresentForm;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Modules\Compiler\ModuleCompiler;
use Flex\Foundation\Modules\Discovery\ModuleDiscoverer;
use Flex\Foundation\Modules\Enums\DiscoverySource;
use Flex\Publication\Contracts\PublicBlockPresenter;
use Flex\Publication\Data\PageView;
use Flex\Publication\PublicBlockPresenterRegistry;
use Flex\Render\Data\BlockPresentation;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Tenant\Enums\IsolationMode;

#[CoversClass(PresentForm::class)]
final class PresentFormTest extends TestCase
{
    private ?ExecutionContext $scope = null;

    private ?PresentForm $presenter = null;

    private Request $request;

    private ContactPermits $permits;

    protected function setUp(): void
    {
        $this->scope = new ExecutionContext(
            installationId: '01950000-0000-7000-8000-000000000001',
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', '01950000-0000-7000-8000-000000000100'),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: '01950000-0000-7000-8000-000000000002',
        );
        $this->request = Request::create('/');
        $this->permits = new ContactPermits(new Encrypter(random_bytes(32), 'AES-256-CBC'));
        $this->presenter = new PresentForm(
            $this->request,
            new Pipeline,
            new Router(new Dispatcher),
            $this->permits,
        );
    }

    public function test_respond_passes_through_when_no_contact_form_applies(): void
    {
        $hero = new BlockPresentation('h1', 'core.hero', 'default', 'main', (object) ['title' => 'Hi']);
        $contact = new BlockPresentation('f1', 'forms.contact', 'default', 'main', (object) ['title' => 'Contact']);
        $expected = new Response('ok', 200);

        $calls = 0;
        $next = static function () use (&$calls, $expected): Response {
            $calls++;

            return $expected;
        };

        $nonFormPage = new PageView(status: 200, code: 'ok', headers: [], owner: 'cms.content', presentations: [$hero]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $nonFormPage, $next));

        $notFoundPage = new PageView(status: 404, code: 'not_found', headers: [], owner: 'cms.content', presentations: [$contact]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $notFoundPage, $next));

        $otherOwnerPage = new PageView(status: 200, code: 'ok', headers: [], owner: 'store.catalog', presentations: [$contact]);
        self::assertSame($expected, $this->presenter()->respond($this->scope(), $otherOwnerPage, $next));

        self::assertSame(3, $calls);
    }

    public function test_present_returns_non_contact_blocks_unchanged_without_touching_session(): void
    {
        $hero = new BlockPresentation('h1', 'core.hero', 'default', 'main', (object) ['title' => 'Hello']);
        $cta = new BlockPresentation('c1', 'core.cta', 'primary', 'actions', (object) ['label' => 'Go']);
        $page = new PageView(status: 200, code: 'ok', headers: [], owner: 'cms.content', presentations: [$hero, $cta]);

        $presented = $this->presenter()->present($this->scope(), $page);

        self::assertSame([$hero, $cta], $presented);
    }

    public function test_contact_permit_binds_the_published_block_to_the_browser_and_restore_epoch(): void
    {
        $session = new Store('session', new ArraySessionHandler(30));
        $session->start();
        $this->request->setLaravelSession($session);
        $view = new PageView(
            status: 200, code: 'ok', headers: [], generation: 4, nodeId: 'page', locale: 'ru', revision: 2,
            presentations: [new BlockPresentation('f1', 'forms.contact', 'default', 'main', (object) [])],
        );
        $site = $this->scope();
        $registry = new PublicBlockPresenterRegistry;
        $registry->registerForType('forms.contact', $this->presenter(...));
        $observer = $this->createMock(PublicBlockPresenter::class);
        $observer->expects(self::once())->method('present')->willReturnCallback(
            static function (ExecutionContext $context, PageView $updated) use ($view): array {
                self::assertNotSame($view->presentations, $updated->presentations);
                self::assertSame($view->toProjection(), $updated->toProjection());

                return $updated->presentations;
            }
        );
        $registry->register($observer);
        $fields = get_object_vars($registry->present($site, $view)[0]->viewData);
        self::assertSame($session->token(), $fields['csrf']);
        self::assertIsString($fields['action']);
        self::assertStringStartsWith('/forms/contact/', $fields['action']);
        $token = substr($fields['action'], strlen('/forms/contact/'));
        $sender = $session->get('forms.sender');
        self::assertIsString($sender);
        $permit = $this->permits->verify($site, $token, $sender);
        self::assertSame('f1', $permit->form);
        self::assertSame('page', $permit->page);
        self::assertSame(4, $permit->generation);
        self::assertSame(2, $permit->revision);
        self::assertSame('ru', $permit->locale);
        self::assertSame(hash('sha256', $sender), $permit->sender);
        self::assertSame($permit->key, $this->permits->verify($site, $token, $sender)->key);

        foreach ([
            [$site, $token, 'other-browser'],
            [$site, 'damaged', $sender],
            [ExecutionContext::fromScalarProjection(['restoreEpoch' => str_repeat('b', 64)] + $site->toScalarProjection()), $token, $sender],
        ] as [$context, $value, $browser]) {
            try {
                $this->permits->verify($context, $value, $browser);
                self::fail('Expected an invalid contact permit to be rejected.');
            } catch (FormException $error) {
                self::assertSame(404, $error->httpStatus);
            }
        }
    }

    public function test_contact_input_uses_exact_normalized_reply_domains(): void
    {
        $options = new FormsOptions(['example.test']);
        $values = ['text' => 'message', 'reply' => 'contact@EXAMPLE.test', '_token' => 'token', '_hp' => ''];
        $input = ContactInput::parse(http_build_query($values), 'token', $options);
        self::assertSame('contact@EXAMPLE.test', $input->reply);
        self::assertSame('message', $input->text);

        $this->expectException(FormException::class);
        $this->expectExceptionCode(422);
        ContactInput::parse(http_build_query(['reply' => 'contact@badexample.test'] + $values), 'token', $options);
    }

    public function test_public_pages_resolve_only_their_presenters_once_per_block_type(): void
    {
        $calls = 0;
        $registry = new PublicBlockPresenterRegistry;
        $registry->registerForType('forms.contact', function () use (&$calls): PresentForm {
            $calls++;

            return $this->presenter();
        });
        $site = $this->scope();
        $hero = new BlockPresentation('h1', 'core.hero', 'default', 'main', (object) []);
        $contact = new BlockPresentation('f1', 'forms.contact', 'default', 'main', (object) []);
        $registry->present($site, new PageView(status: 200, code: 'ok', headers: [], presentations: [$hero]));
        self::assertSame(0, $calls);
        $registry->present($site, new PageView(status: 200, code: 'ok', headers: [], presentations: [$contact, $contact]));
        self::assertSame(1, $calls);
    }

    public function test_forms_module_compiles_offline_with_operations_routes_and_permissions(): void
    {
        $compiled = (new ModuleCompiler)->compile([
            (new ModuleDiscoverer)->fromDefinition(new FormsModule, DiscoverySource::Official),
        ]);

        self::assertFalse($compiled->containsClosures);
        self::assertSame('flexcms/forms', $compiled->permissionTable['forms.read']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['forms.manage']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['submissions.read']);
        self::assertSame('flexcms/forms', $compiled->permissionTable['submissions.delete']);
        self::assertSame('flexcms/forms', $compiled->operationTable['forms.submit']);
        self::assertSame('flexcms/forms', $compiled->blockTable['forms.contact']);
        self::assertArrayHasKey('POST /api/v1/forms/{handle}/submit', $compiled->routeTable);
    }

    private function scope(): ExecutionContext
    {
        return $this->scope ?? throw new \LogicException('Fixture not initialized.');
    }

    private function presenter(): PresentForm
    {
        return $this->presenter ?? throw new \LogicException('Fixture not initialized.');
    }
}
