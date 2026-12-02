<?php

/**
 * Blokbay Crypto Tickets and Revenue Split for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Checkout: creates the order "Awaiting crypto payment", then the Blokbay payment with the shares of the tickets, and redirects to
 * the Blokbay payment page.
 */
class BlokbayticketsPayModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaytickets */
    public $module;

    public function postProcess()
    {
        $cart = $this->context->cart;
        if (!$cart->id || !$cart->id_customer || !$cart->id_address_delivery || !$this->module->active || $this->module->keys()['secret'] === '') {
            Tools::redirect('index.php?controller=order&step=1');
        }
        $customer = new Customer((int) $cart->id_customer);
        $currency = new Currency((int) $cart->id_currency);
        if (!Validate::isLoadedObject($customer) || !BlokbayTicketsApi::supported($currency->iso_code)) {
            Tools::redirect('index.php?controller=order&step=1');
        }
        $this->module->validateOrder(
            (int) $cart->id,
            BlokbayTicketsBridge::awaitingState($this->module, 'BLOKBAYTICKETS_OS_AWAITING'),
            (float) $cart->getOrderTotal(true, Cart::BOTH),
            $this->module->displayName,
            null,
            [],
            (int) $currency->id,
            false,
            $customer->secure_key
        );
        $order = new Order((int) $this->module->currentOrder);
        $res = $this->module->startPayment($order);
        if (empty($res['url'])) {
            PrestaShopLogger::addLog('Blokbay tickets: ' . (isset($res['error']) ? $res['error'] : 'error'), 3, null, 'Order', (int) $order->id);
            $this->failed($order, $cart, !empty($res['refused'])
                ? $this->module->t('This order cannot be paid in crypto. Please choose another payment method.')
                : $this->module->t('The crypto payment could not be created for this order. Please try again or choose another method.'));

            return;
        }
        Tools::redirect($res['url']);
    }

    /**
     * The order was created before the payment: "Payment error" and the cart back to the customer.
     */
    private function failed(Order $order, Cart $cart, $message)
    {
        $history = new OrderHistory();
        $history->id_order = (int) $order->id;
        $history->changeIdOrderState((int) Configuration::get('PS_OS_ERROR'), $order);
        $history->add();
        $copy = $cart->duplicate();
        if (is_array($copy) && !empty($copy['success']) && isset($copy['cart']) && Validate::isLoadedObject($copy['cart'])) {
            $this->context->cookie->__set('id_cart', (int) $copy['cart']->id);
            $this->context->cart = $copy['cart'];
            $this->context->cookie->write();
        }
        $this->errors[] = $message;
        $this->redirectWithNotifications($this->context->link->getPageLink('order', true));
    }
}
