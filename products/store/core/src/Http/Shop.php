<?php

declare(strict_types=1);

namespace FlexStore\Core\Http;

use Commerz\Errors\CommerzException;
use Commerz\Errors\IdempotencyConflict;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Exceptions\CartChanged;
use Commerz\Sales\Orders\Data\OrderId;
use Commerz\Shipping\Facades\Shipping;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Commands\CreateCart;
use FlexStore\Core\Commands\PlaceOrder;
use FlexStore\Core\Commands\QuoteCart;
use FlexStore\Core\Commands\SelectPickup;
use FlexStore\Core\Commands\SetQuantity;
use FlexStore\Core\Commerz\CheckoutAdapter;
use FlexStore\Core\Data\OfferSelection;
use FlexStore\Core\Data\PlaceOrderInput;
use FlexStore\Core\Exceptions\StoreDenied;
use FlexStore\Core\Queries\ListOffers;
use FlexStore\Core\Queries\ReadOrder;
use FlexStore\Core\Support\StrictJson;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

final class Shop extends Controller
{
    /**
     * @param  string  $method
     * @param  array<int|string, mixed>  $parameters
     */
    public function callAction($method, $parameters): Response
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (StoreDenied $error) {
            $code = match ($error->getMessage()) {
                'store_restricted' => 'store_restricted',
                'unavailable' => 'unavailable',
                'slug_conflict', 'binding_conflict', 'idempotency_conflict' => $error->getMessage(),
                default => $error->httpStatus() === 404 ? 'not_found' : 'forbidden',
            };

            return response()->json(['error' => $code], $error->httpStatus());
        } catch (IdempotencyConflict) {
            return response()->json(['error' => 'idempotency_conflict'], 409);
        } catch (CartChanged) {
            return response()->json(['error' => 'cart_changed'], 409);
        } catch (CommerzException) {
            return response()->json(['error' => 'unavailable'], $method === 'offers' ? 503 : 409);
        } catch (InvalidArgumentException) {
            return response()->json(['error' => 'invalid_input'], 422);
        }
    }

    public static function routes(): void
    {
        Route::post('carts', [self::class, 'submit']);
        Route::post('carts/{cartId}/{action}', [self::class, 'submit'])
            ->whereUuid('cartId')->whereIn('action', ['quantity', 'pickup', 'quotes']);
        Route::post('orders', [self::class, 'submit'])->defaults('action', 'orders');
        Route::get('orders/{orderId}', [self::class, 'show'])->whereUuid('orderId');
    }

    public function offers(Request $request, ListOffers $offers): Response
    {
        $query = $request->query->all();
        $ids = $query['ids'] ?? null;
        if (array_diff(array_keys($query), ['ids']) !== []
            || (array_key_exists('ids', $query) && (! is_string($ids) || strlen($ids) > 512))) {
            throw new InvalidArgumentException;
        }
        $selection = $ids === null ? null : new OfferSelection(explode(',', $ids));
        $list = $offers->handle(app(ExecutionContext::class), app(Principal::class), $selection);
        if (! $request->session()->has('store.guest')) {
            $request->session()->put('store.guest', bin2hex(random_bytes(32)));
        }
        if ($request->is('api/*')) {
            return response()->json($list, 200, ['X-CSRF-Token' => csrf_token()]);
        }

        return response()->view('store-core::shop', ['offers' => $list->items]);
    }

    public function productBySlug(Request $request, string $slug, ListOffers $offers): Response
    {
        $list = $offers->handle(app(ExecutionContext::class), app(Principal::class), null);
        $matched = [];
        foreach ($list->items as $offer) {
            if ($offer->variantId === $slug || strtolower($offer->title) === strtolower($slug)) {
                $matched[] = $offer;
            }
        }
        if ($matched === []) {
            throw new StoreDenied('not_found', 404);
        }
        if (! $request->session()->has('store.guest')) {
            $request->session()->put('store.guest', bin2hex(random_bytes(32)));
        }

        return response()->view('store-core::shop', ['offers' => $matched, 'slug' => $slug]);
    }

    public function submit(Request $request, CartAccess $access): Response
    {
        $context = app(ExecutionContext::class);
        $principal = app(Principal::class);
        $access->subject($context, $principal);
        $action = $request->route('action') ?? 'create';
        $cart = $request->route('cartId');
        if ($cart !== null) {
            if (! is_string($cart)) {
                throw new InvalidArgumentException;
            }
            $access->assertOwned($context, $principal, new CartId($cart));
        }
        $api = $request->is('api/*');
        $csrf = csrf_token();
        $token = $api ? $request->header('X-CSRF-Token') : ($request->request->all()['_token'] ?? null);
        if (! is_string($csrf) || ! is_string($token) || ! hash_equals($csrf, $token)) {
            return response()->json(['error' => 'csrf'], 419);
        }
        $key = $api ? $request->header('Idempotency-Key') : ($request->request->all()['clientKey'] ?? null);
        if ($key === null || $key === '') {
            return response()->json(['error' => 'missing_idempotency_key'], 400);
        }
        if (! is_string($key) || $request->query->count() > 0) {
            throw new InvalidArgumentException;
        }
        $body = $this->payload($request, $api);
        if ($action === 'orders') {
            $receipt = app(PlaceOrder::class)->handle($context, $principal, PlaceOrderInput::fromArray($body, $key));
            if (! $receipt->isPlaced() || $receipt->orderId === null || $receipt->acceptedAt === null || $receipt->total === null) {
                $rejected = response()->json(['error' => $receipt->rejectionCode], 409);
                if ($receipt->replayed) {
                    $rejected->headers->set('Idempotent-Replayed', 'true');
                }

                return $rejected;
            }
            $response = $api ? response()->json([
                'orderId' => $receipt->orderId->value,
                'offerId' => $receipt->offerId,
                'acceptedAt' => $receipt->acceptedAt->format(DATE_ATOM),
                'cartVersion' => $receipt->cartVersion,
                'testMode' => $receipt->testMode,
                'total' => CheckoutAdapter::money($receipt->total),
                'atAcceptance' => ['order' => 'placed', 'payment' => 'unpaid', 'fulfillment' => 'unfulfilled'],
            ], 201) : redirect('/orders/'.$receipt->orderId->value, 303);
            if ($receipt->replayed) {
                $response->headers->set('Idempotent-Replayed', 'true');
            }

            return $response;
        }
        if (array_key_exists('cartId', $body)) {
            throw new InvalidArgumentException;
        }
        $selected = null;
        if (! $api && $action === 'create') {
            $alias = $body['variantId'] ?? null;
            if (! is_string($alias)) {
                throw new InvalidArgumentException;
            }
            $selected = app(ListOffers::class)->handle($context, $principal, new OfferSelection([$alias]))->items[0] ?? null;
            if ($selected === null || ! $selected->available) {
                throw new InvalidArgumentException;
            }
            unset($body['variantId']);
        }
        $command = match ($action) {
            'create' => CreateCart::class,
            'quantity' => SetQuantity::class,
            'pickup' => SelectPickup::class,
            'quotes' => QuoteCart::class,
            default => throw new InvalidArgumentException,
        };
        $result = app($command)->handle($context, $principal, $key, is_string($cart) ? ['cartId' => $cart] + $body : $body);
        if ($api) {
            return response()->json($result, in_array($action, ['create', 'quotes'], true) ? 201 : 200);
        }
        $pickup = config('store.pickup');
        $point = ($action === 'quantity' && is_array($pickup) && is_string($pickup['provider'] ?? null) && is_string($pickup['code'] ?? null))
            ? Shipping::pickupPoints()->findView($pickup['provider'], $pickup['code'])
            : null;

        return response()->view('store-core::shop', [
            'action' => $action,
            'result' => $result,
            'point' => $point,
            'pickup' => $pickup,
            'selected' => $selected,
        ]);
    }

    public function show(Request $request, string $orderId): Response
    {
        $order = app(ReadOrder::class)->handle(app(ExecutionContext::class), app(Principal::class), new OrderId($orderId));

        return $request->is('api/*') ? response()->json($order) : response()->view('store-core::shop', ['order' => $order]);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, bool $api): array
    {
        if ($api) {
            if (! $request->isJson()) {
                throw new InvalidArgumentException;
            }

            return StrictJson::decodeObject($request->getContent(), 4096, 5);
        }
        /** @var array<string, mixed> $data */
        $data = $request->request->all();
        unset($data['_token'], $data['clientKey']);
        foreach (['quantity', 'expectedVersion', 'cartVersion'] as $field) {
            if (isset($data[$field])) {
                if (! is_string($data[$field]) || preg_match('/\A[1-9]\d{0,8}\z/', $data[$field]) !== 1) {
                    throw new InvalidArgumentException;
                }
                $data[$field] = (int) $data[$field];
            }
        }

        return $data;
    }
}
