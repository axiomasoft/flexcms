<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Filament;

use Commerz\Errors\CommerzException;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexStore\Storefront\Commerz\ManageCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final readonly class CatalogPage
{
    public function __construct(private ManageCatalog $catalog) {}

    public function index(Request $request): Response
    {
        $rows = $this->catalog->rows(app(SiteScope::class));
        $search = $request->query('search', '');
        if (! is_string($search) || mb_strlen($search) > 120) {
            throw new Denied('catalog_input', 422);
        }

        return $this->page($rows, $search);
    }

    public function submit(Request $request): Response
    {
        $site = app(SiteScope::class);
        try {
            /** @var array<string, mixed> $post */
            $post = $request->post();
            [$change, $replayed] = $this->catalog->submit($site, static fn (): array => array_diff_key($post, ['_token' => true]));
        } catch (CommerzException) {
            return $this->problem('Не удалось сохранить товар. Проверьте, свободны ли адрес и оба SKU.', 409);
        } catch (Denied $error) {
            return match ($error->getMessage()) {
                'catalog_input' => $this->problem('Проверьте название, адрес, SKU и целые значения цены и прихода.', 422),
                'idempotency_conflict' => $this->problem('Эта форма уже отправлена с другими данными. Откройте каталог заново.', 409),
                'slug_conflict' => $this->problem('Адрес уже занят. Укажите другой адрес товара.', 409),
                'unavailable' => $this->problem('Вариант уже снят с продажи.', 409),
                default => throw $error,
            };
        }
        $data = $change->fields;
        $notice = match ($change->action) {
            'create' => "Созданы варианты {$data['handle']}-a и {$data['handle']}-b. Цены и приход сохранены.",
            'save' => "{$data['alias']} · Цена {$data['price']} коп. · Приход {$data['stock']} шт.",
            'withdraw' => "{$data['alias']} · Предложение снято.",
            default => throw new Denied('catalog_input', 422),
        };

        if ($replayed) {
            $notice = 'Повтор запроса. Изменения уже учтены. '.$notice;
        }

        return $this->page($this->catalog->rows($site), '', $notice)
            ->header('Idempotent-Replayed', $replayed ? 'true' : 'false');
    }

    private function problem(string $message, int $status): Response
    {
        return response()->view('storefront::catalog', ['message' => $message], $status, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @param  list<array{alias: string, name: string, sku: string, price: int, onHand: int, available: int, active: bool}>  $rows
     */
    private function page(array $rows, string $search, string $notice = ''): Response
    {
        if ($search !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => mb_stripos(implode(' ', [$row['sku'], $row['name'], $row['alias']]), $search) !== false,
            ));
        }

        return response()->view('storefront::catalog', ['rows' => $rows, 'search' => $search, 'notice' => $notice], 200, ['Cache-Control' => 'private, no-store']);
    }
}
