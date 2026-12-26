<?php

declare(strict_types=1);

namespace FlexCMS\Tests\Acceptance\Wave2;

use Commerz\Catalog\Facades\Catalog;
use Commerz\Catalog\Products\Data\UpdateProduct;
use Commerz\Identity\IdempotencyKey;
use Commerz\Measures\LocalizedText;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Enums\DeliveryMode;
use Commerz\Sales\Carts\Contracts\ConditionalCartChanges;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\ChangePickup;
use Commerz\Sales\Checkout\BeforeCheckout;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Facades\Sales;
use Commerz\Shipping\Facades\Shipping;
use Commerz\Shipping\PickupPoints\Data\UpsertPickupPoint;
use Composer\InstalledVersions;
use FlexCMS\Release\CompileProfile;
use FlexCMS\Release\ProfileInput;
use FlexCMS\Release\ReadWorkspace;
use FlexCMS\Tests\Acceptance\P6\ObservedPlacement;
use FlexCMS\Tests\Acceptance\P6\ShopFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Process;

use function FlexCMS\Release\readJson;

require_once dirname(__DIR__, 3).'/tools/release/CompileProfile.php';

final class CommerzProvenanceTest extends TestCase
{
    private const PIN = 'f29f9fdecae70edb51129806df8e60106b707f67';

    private const VERSION = '0.1.20261217';

    private const PACKAGES = [
        'axiomasoft/commerz', 'axiomasoft/commerz-catalog', 'axiomasoft/commerz-inventory',
        'axiomasoft/commerz-pricing', 'axiomasoft/commerz-sales', 'axiomasoft/commerz-shipping',
    ];

    private function profile(): string
    {
        $profile = (string) getenv('PROFILE');
        self::assertContains($profile, ['cms', 'store']);

        return $profile;
    }

    private function resetShop(): ShopFixture
    {
        require_once dirname(__DIR__).'/P6/ShopFixture.php';
        require_once dirname(__DIR__).'/P6/ObservedPlacement.php';
        static $booted = false;
        if (! $booted) {
            ShopFixture::bootApplication();
            // Laravel installs these once; leave PHPUnit's handlers in charge of this file.
            restore_error_handler();
            restore_exception_handler();
            $booted = true;
        }
        ShopFixture::resetDatabase();

        return ShopFixture::build();
    }

    public function test_pinned_dist_lock_vendor_and_actually_loaded_providers_agree(): void
    {
        $repo = dirname(__DIR__, 3);
        $profile = $this->profile();
        // The production pre-boot path verifies archive hashes and every installed file.
        $workspace = (new ReadWorkspace)->read($repo.'/profiles/workspace.json');
        $plan = (new CompileProfile)->handle(new ProfileInput($profile, getcwd(), $workspace));
        $unit = readJson($repo.'/profiles/workspace.json')['commerz'];
        self::assertSame(self::PIN, $unit['commit']);
        self::assertSame(self::VERSION, $unit['version']);
        $lock = array_column(readJson('composer.lock')['packages'], null, 'name');
        $installed = array_column(readJson('vendor/composer/installed.json')['packages'], null, 'name');
        $commerce = static fn (array $packages): array => array_values(array_filter(
            array_keys($packages), static fn (string $name): bool => str_starts_with($name, 'axiomasoft/commerz'),
        ));
        $expected = $profile === 'store' ? self::PACKAGES : [];
        self::assertSame($expected, $commerce($lock));
        self::assertSame($expected, $commerce($installed));

        $process = new Process([PHP_BINARY, $repo.'/tools/release/probe.php'], getcwd());
        $process->mustRun();
        $boot = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $providers = readJson($repo.'/profiles/providers.json');
        foreach (self::PACKAGES as $name) {
            $fact = $workspace->origins[$name];
            self::assertSame(self::PIN, $fact['commit']);
            self::assertSame(self::VERSION, $fact['version']);
            self::assertSame($profile === 'store', in_array($providers[$name], $plan->providers(), true));
            self::assertSame($profile === 'store', in_array($providers[$name], $boot['loaded'], true));
            self::assertSame($profile === 'store', InstalledVersions::isInstalled($name));
            if ($profile === 'store') {
                self::assertSame(self::PIN, InstalledVersions::getReference($name));
                self::assertSame(self::VERSION, InstalledVersions::getPrettyVersion($name));
                self::assertSame($fact['commit'], $lock[$name]['dist']['reference']);
                self::assertSame($fact['sha1'], $lock[$name]['dist']['shasum']);
                self::assertSame('file:///dist/'.$fact['sha256'].'.zip', $lock[$name]['dist']['url']);
                self::assertSame(realpath(InstalledVersions::getInstallPath($name)).'/src',
                    dirname((new ReflectionClass($providers[$name]))->getFileName()));
            }
        }
    }

    public static function substitutedPackages(): iterable
    {
        foreach (self::PACKAGES as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('substitutedPackages')]
    public function test_same_version_different_archive_is_rejected_before_boot(string $name): void
    {
        $repo = dirname(__DIR__, 3);
        $workspace = (new ReadWorkspace)->read($repo.'/profiles/workspace.json');
        $packages = array_column(readJson($repo.'/profiles/store/composer.lock')['packages'], null, 'name');
        ReadWorkspace::validate('store', $packages, $workspace->origins, $workspace->roots['store']);
        $packages[$name]['dist']['url'] = 'file:///dist/'.str_repeat('0', 64).'.zip';
        $packages[$name]['dist']['shasum'] = str_repeat('0', 40);
        self::assertSame(self::VERSION, $packages[$name]['version']);
        self::assertSame(self::PIN, $packages[$name]['dist']['reference']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('origin '.$name);
        ReadWorkspace::validate('store', $packages, $workspace->origins, $workspace->roots['store']);
    }

    public function test_pinned_p6_has_whole_item_cart_and_local_confirmed_checkout(): void
    {
        if ($this->profile() === 'cms') {
            self::assertFalse(class_exists(AddCartLine::class));
            self::assertFalse(interface_exists(ConfirmedCheckout::class));

            return;
        }

        self::assertSame(['cart', 'sellable', 'quantity'], array_map(
            static fn ($parameter): string => $parameter->getName(),
            (new ReflectionMethod(AddCartLine::class, '__construct'))->getParameters(),
        ));
        self::assertTrue(interface_exists(ConditionalCartChanges::class));
        self::assertTrue(interface_exists(ConfirmedCheckout::class));
        self::assertFalse(class_exists(BeforeCheckout::class));
    }

    public static function equalTotalChanges(): iterable
    {
        yield 'replace pickup point' => ['pickup', 'cart_changed'];
        yield 'change catalog terms' => ['catalog', 'quote_changed'];
    }

    public function test_verified_dist_reboot_keeps_receipt_and_single_reservation(): void
    {
        if ($this->profile() === 'cms') {
            self::assertFalse(class_exists(Sales::class));

            return;
        }

        $fixture = $this->resetShop();
        $cart = $fixture->createCartWithItem($fixture->mugV1, 1);
        $cart = $fixture->selectLocalPickup($cart->id);
        $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id, expectedVersion: $cart->version,
            scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
        ));
        $command = new ConfirmOffer(
            cart: $cart->id, offerId: $offer->offerId, cartVersion: $cart->version,
            termsHash: $offer->termsHash, expectedTotal: $offer->total,
            idempotencyKey: IdempotencyKey::of('t25-return-dist'),
            scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
        );
        $placed = Sales::confirmedCheckout()->confirm($command);
        self::assertTrue($placed->isPlaced());

        // Reload the verified release through its real boot entry, preserving the database.
        // This proves return to this dist, not downgrade from an unaccepted upstream schema.
        $repo = dirname(__DIR__, 3);
        (new Process(['sh', $repo.'/tools/release/boot.sh'], getcwd()))->mustRun();
        $reader = new Process([PHP_BINARY, '-d', 'memory_limit=512M', '-r', <<<'PHP'
            require 'vendor/autoload.php';
            require '/repo/tests/Acceptance/P6/ShopFixture.php';
            FlexCMS\Tests\Acceptance\P6\ShopFixture::bootApplication();
            $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $receipt = Commerz\Sales\Facades\Sales::confirmedCheckout()->confirm(
                new Commerz\Sales\Checkout\Data\ConfirmOffer(
                    cart: new Commerz\Sales\Carts\Data\CartId($input['cart']),
                    offerId: $input['offer'], cartVersion: $input['version'], termsHash: $input['hash'],
                    expectedTotal: Commerz\Money\Money::ofMinor($input['total'], $input['currency']),
                    idempotencyKey: Commerz\Identity\IdempotencyKey::of('t25-return-dist'),
                    scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
                ),
            );
            $accepted = Commerz\Sales\Facades\Sales::confirmedCheckout()->acceptedForOrder($receipt->orderId);
            echo json_encode([
                $receipt->isPlaced(), $receipt->replayed, $receipt->orderId->value, $receipt->eventId,
                $accepted !== null,
                Illuminate\Support\Facades\DB::table('cmz_orders')->count(),
                Illuminate\Support\Facades\DB::table('cmz_stock_reservations')->count(),
                (int) Illuminate\Support\Facades\DB::table('cmz_stock_levels')->sum('reserved'),
            ], JSON_THROW_ON_ERROR);
            PHP], getcwd());
        $reader->setInput(json_encode([
            'cart' => $cart->id->value, 'offer' => $offer->offerId, 'version' => $cart->version,
            'hash' => $offer->termsHash, 'total' => $offer->total->amountMinor,
            'currency' => $offer->total->currency->code,
        ], JSON_THROW_ON_ERROR));
        $reader->mustRun();
        self::assertSame([true, true, $placed->orderId->value, $placed->eventId, true, 1, 1, 1],
            json_decode($reader->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    #[DataProvider('equalTotalChanges')]
    public function test_old_offer_cannot_place_after_equal_total_change(string $change, string $rejection): void
    {
        if ($this->profile() === 'cms') {
            self::assertFalse(class_exists(Sales::class));

            return;
        }

        $fixture = $this->resetShop();
        $version = (int) DB::scalar("select current_setting('server_version_num')::integer");
        self::assertGreaterThanOrEqual(170000, $version);
        self::assertLessThan(180000, $version);
        $cart = $fixture->createCartWithItem($fixture->mugV1, 1);
        $cart = $fixture->selectLocalPickup($cart->id);
        $offer = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id, expectedVersion: $cart->version,
            scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
        ));

        if ($change === 'pickup') {
            Shipping::pickupPoints()->upsert(new UpsertPickupPoint(
                ShopFixture::POINT_PROVIDER, 't25-other', LocalizedText::of('ru', 'Другой тестовый пункт'),
                ShopFixture::pointAddress('Проезд Макетов, 25'), DeliveryMode::LocalPickup,
            ));
            Sales::conditionalCartChanges()->pickup(new ChangePickup(
                $cart->id, $cart->version, new PickupChoice(
                    ShopFixture::LOCAL_PICKUP_METHOD, DeliveryMode::LocalPickup,
                    ShopFixture::POINT_PROVIDER, 't25-other',
                ),
            ));
        } else {
            // Public Catalog writer acquires SaleTermsGuard::exclusive in its own transaction.
            $product = Catalog::products()->findByHandle('mug');
            Catalog::products()->update(new UpdateProduct(
                $product->id, name: LocalizedText::of('ru', 'Кружка с изменённым условием'),
            ));
        }

        $current = Sales::carts()->find($cart->id);
        $fresh = Sales::confirmedCheckout()->quote(new QuoteOffer(
            cart: $cart->id, expectedVersion: $current->version,
            scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
        ));
        self::assertSame($offer->total->amountMinor, $fresh->total->amountMinor);
        self::assertSame($offer->total->currency->code, $fresh->total->currency->code);
        self::assertNotSame($offer->termsHash, $fresh->termsHash);
        $receipt = Sales::confirmedCheckout()->confirm(new ConfirmOffer(
            cart: $cart->id, offerId: $offer->offerId, cartVersion: $cart->version,
            termsHash: $offer->termsHash, expectedTotal: $offer->total,
            idempotencyKey: IdempotencyKey::of('t25-'.$change),
            scopeRef: 't25:synthetic', subjectRef: 'guest:t25', testMode: true,
        ));
        self::assertFalse($receipt->isPlaced());
        self::assertSame($rejection, $receipt->rejectionCode);
        $state = ObservedPlacement::captureState($fixture);
        foreach (['ordersCount', 'cartPlacementsCount', 'reservationsCount', 'outboxOrderPlacedCount', 'reserved'] as $field) {
            self::assertSame(0, $state[$field], $field);
        }
        self::assertSame(1, $state['available']);
    }
}
