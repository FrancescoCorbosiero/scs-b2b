<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\UserRepository;
use App\Service\CartService;
use App\Service\Discount;
use App\Service\OrderService;
use App\Service\ShippingService;
use App\Service\VatService;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CartController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly CartService $cart,
        private readonly VatService $vat,
        private readonly ShippingService $shipping,
        private readonly Lang $lang,
        private readonly UserRepository $users,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $detail = $this->cart->detail();

        // stima VAT sul paese selezionato in header (senza P.IVA: il reverse
        // charge eventuale si applica al checkout) — feedback visivo immediato.
        // La spedizione è parte dell'imponibile (spesa accessoria).
        $vat = $this->vat->resolve($this->session->country(), null);
        $shipping = $this->shipping->quote($detail['total_items']);
        $discount = $this->customerDiscount($detail['total_amount']);
        $taxable = OrderService::taxableBase($detail['total_amount'], $shipping['amount'], $discount['discount_amount']);
        $vatAmount = VatService::vatAmount($taxable, $vat['rate']);

        return $this->view->render($response, 'cart/index.twig', [
            'cart' => $detail,
            'cart_vat' => [
                'country' => $vat['country_code'],
                'scheme' => $vat['scheme'],
                'rate' => $vat['rate'],
                'amount' => $vatAmount,
                'gross' => VatService::grossTotal($taxable, $vatAmount),
            ],
            'discount' => $discount,
            'shipping' => $shipping,
            'min_order_items' => $this->cart->minOrderItems(),
            'meets_minimum' => $detail['total_items'] >= $this->cart->minOrderItems(),
        ]);
    }

    public function add(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $sku = is_string($body['sku'] ?? null) ? trim($body['sku']) : '';
        if ($sku === '' || !$this->cart->addProduct($sku)) {
            $this->session->flash('error', $this->lang->t('cart.product_not_found'));

            return Http::redirect($response, Http::safeInternalPath($body['redirect'] ?? null, '/catalogo'));
        }

        return Http::redirect($response, '/carrello#' . rawurlencode($sku));
    }

    /**
     * Aggiornamento quantità di una taglia. Risponde in JSON alle richieste
     * fetch (X-Requested-With), con redirect ai form senza JavaScript.
     * Il JSON contiene SOLO quantità e totali netti di listino (VAT esclusa).
     */
    public function update(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $sku = is_string($body['sku'] ?? null) ? trim($body['sku']) : '';
        $sizeEu = is_string($body['size_eu'] ?? null) ? trim($body['size_eu']) : '';
        $qty = is_numeric($body['qty'] ?? null) ? (int) $body['qty'] : 0;

        $applied = $sku !== '' && $sizeEu !== '' ? $this->cart->setQuantity($sku, $sizeEu, $qty) : 0;

        if ($request->getHeaderLine('X-Requested-With') === 'fetch') {
            $detail = $this->cart->detail();
            $productTotal = '0.00';
            $productItems = 0;
            foreach ($detail['products'] as $product) {
                if ($product['sku'] === $sku) {
                    $productTotal = $product['product_total'];
                    $productItems = $product['product_items'];
                }
            }

            $shipping = $this->shipping->quote($detail['total_items']);

            return Http::json($response, [
                'ok' => true,
                'applied' => $applied,
                'product_items' => $productItems,
                'product_total' => $productTotal,
                'total_items' => $detail['total_items'],
                'total_amount' => $detail['total_amount'],
                'discount_amount' => $this->customerDiscount($detail['total_amount'])['discount_amount'],
                'shipping_amount' => $shipping['amount'],
                'shipping_free' => $shipping['free'],
                'shipping_items_to_free' => $shipping['items_to_free'],
                'meets_minimum' => $detail['total_items'] >= $this->cart->minOrderItems(),
            ]);
        }

        return Http::redirect($response, '/carrello#' . rawurlencode($sku));
    }

    public function takeAll(Request $request, Response $response): Response
    {
        $sku = $this->skuFrom($request);
        if ($sku !== '') {
            $this->cart->takeAll($sku);
        }

        return Http::redirect($response, '/carrello#' . rawurlencode($sku));
    }

    public function clearProduct(Request $request, Response $response): Response
    {
        $sku = $this->skuFrom($request);
        if ($sku !== '') {
            $this->cart->clearProduct($sku);
        }

        return Http::redirect($response, '/carrello#' . rawurlencode($sku));
    }

    public function remove(Request $request, Response $response): Response
    {
        $sku = $this->skuFrom($request);
        if ($sku !== '') {
            $this->cart->removeProduct($sku);
        }

        return Http::redirect($response, '/carrello');
    }

    /** @return array{discount_type: string, discount_value: string, discount_amount: string, discount_label: string|null} */
    private function customerDiscount(string $goodsAmount): array
    {
        $userId = $this->session->userId();

        return Discount::forCustomer($userId !== null ? $this->users->findActive($userId) : null, $goodsAmount);
    }

    private function skuFrom(Request $request): string
    {
        $body = (array) ($request->getParsedBody() ?? []);

        return is_string($body['sku'] ?? null) ? trim($body['sku']) : '';
    }
}
