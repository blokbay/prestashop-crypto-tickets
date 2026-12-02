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

require_once __DIR__ . '/classes/BlokbayTicketsApi.php';
require_once __DIR__ . '/classes/BlokbayTicketsBridge.php';
require_once __DIR__ . '/classes/BlokbayTicketsConnect.php';
require_once __DIR__ . '/classes/BlokbayTicketsWallet.php';
require_once __DIR__ . '/classes/BlokbayTicketsShares.php';
require_once __DIR__ . '/classes/BlokbayTicketsStore.php';

use PrestaShop\PrestaShop\Core\Payment\PaymentOption;

/**
 * Event tickets paid in crypto with the revenue split between the organizer, the venue and up to 5 more partners (7 wallets at most,
 * the main one included) at the moment of payment, through the "split" field of the Blokbay API. Same planner and rounding as the
 * Blokbay Crypto Tickets plugin for WooCommerce. When an order cannot be split, the payment goes in full to the wallet of the
 * Blokbay account and the order lists the parts to pay by hand.
 */
class Blokbaytickets extends PaymentModule
{
    public const PREFIX = 'BLOKBAYTICKETS';
    public const CONF = [
        'BLOKBAYTICKETS_CONNECTED', 'BLOKBAYTICKETS_WEBHOOK_SEEN', 'BLOKBAYTICKETS_COINS', 'BLOKBAYTICKETS_CONNECT_STATUS', 'BLOKBAYTICKETS_CONNECT_STATE',
        'BLOKBAYTICKETS_SECRET_KEY', 'BLOKBAYTICKETS_PUBLIC_KEY', 'BLOKBAYTICKETS_WEBHOOK_SECRET', 'BLOKBAYTICKETS_BASE_URL',
        'BLOKBAYTICKETS_MAIN_WALLET', 'BLOKBAYTICKETS_MAIN_NAME', 'BLOKBAYTICKETS_FALLBACK', 'BLOKBAYTICKETS_SHOP_UID',
        'BLOKBAYTICKETS_OS_AWAITING', 'BLOKBAYTICKETS_SPLIT_OFF', 'BLOKBAYTICKETS_SPLIT_STATE',
    ];
    public const HOOKS = ['paymentOptions', 'displayPaymentReturn', 'actionPresentPaymentOptions', 'actionDispatcher', 'displayAdminOrderMain', 'displayAdminOrderLeft'];
    public const SUMMARY_LIMIT = 2000;
    /** Errors of the API after which the order is paid in full to the main wallet (the split is not possible for that order). */
    public const FALLBACK_ERRORS = ['split_unavailable', 'amount', 'min', 'rest', 'too_many', 'blocked', 'others', 'wallet_reserved', 'wallet_token'];

    public function __construct()
    {
        $this->name = 'blokbaytickets';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.0';
        $this->author = 'Blokbay';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->controllers = ['pay', 'webhook'];
        $this->ps_versions_compliancy = ['min' => '1.7.6.0', 'max' => '9.99.99'];
        parent::__construct();
        $this->displayName = $this->l('Blokbay Crypto Tickets and Revenue Split');
        $this->description = $this->l('Sell event tickets for crypto (USDT, USDC). At the moment of payment a public contract pays each share straight to the wallets of the organizer, the venue and the other partners. 1% per payment, no fixed costs, Blokbay never holds the money.');
        $this->confirmUninstall = $this->l('Remove the shares of your events and the settings? Your orders are not deleted.');
    }

    public function install()
    {
        if (!parent::install() || !BlokbayTicketsStore::install()) {
            return false;
        }
        foreach (self::HOOKS as $hook) {
            $this->registerHook($hook);
        }
        Configuration::updateValue('BLOKBAYTICKETS_BASE_URL', BlokbayTicketsApi::DEFAULT_BASE);
        Configuration::updateValue('BLOKBAYTICKETS_FALLBACK', 'single');
        Configuration::updateValue('BLOKBAYTICKETS_SHOP_UID', bin2hex(random_bytes(8)));

        return (bool) BlokbayTicketsBridge::awaitingState($this, 'BLOKBAYTICKETS_OS_AWAITING');
    }

    public function uninstall()
    {
        foreach (self::CONF as $key) {
            Configuration::deleteByName($key);
        }
        BlokbayTicketsStore::uninstall();

        return parent::uninstall();
    }

    public function t($string, $iso = null)
    {
        return BlokbayTicketsBridge::text($this, $string, $iso);
    }

    public function keys()
    {
        return BlokbayTicketsBridge::keys(self::PREFIX);
    }

    public function api()
    {
        $k = $this->keys();

        return new BlokbayTicketsApi($k['secret'], $k['base']);
    }

    public function shopUid()
    {
        $uid = (string) Configuration::get('BLOKBAYTICKETS_SHOP_UID');
        if (!preg_match('/^[0-9a-f]{16}$/', $uid)) {
            $uid = bin2hex(random_bytes(8));
            Configuration::updateValue('BLOKBAYTICKETS_SHOP_UID', $uid);
        }

        return $uid;
    }

    public function mainWallet()
    {
        return BlokbayTicketsWallet::normalize((string) Configuration::get('BLOKBAYTICKETS_MAIN_WALLET'));
    }

    public static function decimals($currency)
    {
        $c = strtoupper((string) $currency);

        return isset(BlokbayTicketsApi::CURRENCIES[$c]) ? BlokbayTicketsApi::CURRENCIES[$c] : 2;
    }

    /* Plan of an order */

    /**
     * One line for the planner: event, quantity, amount with tax (minor units) and shares of the product.
     */
    public function line($idProduct, $productName, $qty, $gross)
    {
        $ev = BlokbayTicketsStore::event((int) $idProduct);
        $name = $ev && $ev['event_name'] !== '' ? $ev['event_name'] : (string) $productName;

        return [
            'event' => $ev && $ev['event_name'] !== '' ? 'e:' . Tools::strtolower($ev['event_name']) : 'p:' . (int) $idProduct,
            'event_name' => $name,
            'ticket' => (bool) $ev,
            'qty' => (int) $qty,
            'gross' => (int) $gross,
            'config' => $ev ? $ev['config'] : null,
        ];
    }

    public function orderLines(Order $order, $dec)
    {
        $lines = [];
        foreach ($order->getProducts() as $p) {
            $lines[] = $this->line((int) $p['product_id'], (string) $p['product_name'], (int) $p['product_quantity'], BlokbayTicketsShares::to_minor($p['total_price_tax_incl'], $dec));
        }

        return $lines;
    }

    public function cartLines(Cart $cart, $dec)
    {
        $lines = [];
        foreach ($cart->getProducts() as $p) {
            $lines[] = $this->line((int) $p['id_product'], (string) $p['name'], (int) $p['cart_quantity'], BlokbayTicketsShares::to_minor($p['total_wt'], $dec));
        }

        return $lines;
    }

    public function plan($total, $currency, array $lines)
    {
        return BlokbayTicketsShares::plan([
            'total' => (int) $total,
            'currency' => $currency,
            'main_wallet' => $this->mainWallet(),
            'main_name' => (string) Configuration::get('BLOKBAYTICKETS_MAIN_NAME'),
            'lines' => $lines,
        ]);
    }

    /**
     * True when the split was refused by the account in the last hour (orders are then sent as normal payments).
     */
    public static function splitOff()
    {
        return (int) Configuration::get('BLOKBAYTICKETS_SPLIT_OFF') > time();
    }

    public static function cartHasTickets($cart)
    {
        if (!($cart instanceof Cart) || !$cart->id) {
            return false;
        }
        foreach ($cart->getProducts() as $p) {
            if (BlokbayTicketsStore::event((int) $p['id_product'])) {
                return true;
            }
        }

        return false;
    }

    /* Checkout */

    /**
     * "Pay with crypto (USDT, USDC)" for carts with a ticket or event product that has shares. With the "refuse" choice the option
     * is hidden when the cart cannot be split.
     */
    public function hookPaymentOptions($params)
    {
        $cart = isset($params['cart']) ? $params['cart'] : null;
        if (!$this->active || $this->keys()['secret'] === '' || !self::cartHasTickets($cart)) {
            return [];
        }
        $currency = new Currency((int) $cart->id_currency);
        if (!BlokbayTicketsApi::supported($currency->iso_code)) {
            return [];
        }
        if (Configuration::get('BLOKBAYTICKETS_FALLBACK') === 'refuse') {
            $dec = self::decimals($currency->iso_code);
            $plan = $this->plan(BlokbayTicketsShares::to_minor($cart->getOrderTotal(true, Cart::BOTH), $dec), strtoupper($currency->iso_code), $this->cartLines($cart, $dec));
            if (!($plan['mode'] === 'single' || ($plan['mode'] === 'split' && !self::splitOff()))) {
                return [];
            }
        }
        $option = new PaymentOption();
        $option->setModuleName($this->name)
            ->setCallToActionText($this->t('Pay with crypto (USDT, USDC)'))
            ->setAdditionalInformation(htmlspecialchars($this->t('Pay from your wallet or an exchange.'), ENT_QUOTES, 'UTF-8'))
            ->setAction($this->context->link->getModuleLink($this->name, 'pay', [], true));

        return [$option];
    }

    /**
     * When this module offers the payment, the plain crypto option of the Blokbay payment module is hidden, so that tickets are
     * always paid with their shares (PrestaShop 1.7.7 and later).
     */
    public function hookActionPresentPaymentOptions($params)
    {
        if (!isset($params['paymentOptions']) || !is_array($params['paymentOptions']) || !isset($params['paymentOptions']['blokbay'])) {
            return;
        }
        $ours = !empty($params['paymentOptions'][$this->name]);
        if ($ours || (Configuration::get('BLOKBAYTICKETS_FALLBACK') === 'refuse' && self::cartHasTickets($this->context->cart))) {
            unset($params['paymentOptions']['blokbay']);
        }
    }

    /**
     * Recipients of a split plan in the format of the API "split" field.
     */
    public static function apiSplit(array $plan, $dec)
    {
        $out = [];
        foreach ($plan['recipients'] as $r) {
            $row = ['wallet' => $r['wallet']];
            if ($r['name'] !== '') {
                $row['name'] = $r['name'];
            }
            if ($r['rest']) {
                $row['rest'] = true;
            } else {
                $row['role'] = 'other';
                $row['amount'] = BlokbayTicketsShares::minor_str($r['net'], $dec);
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Why an order could not be split, for the order message.
     */
    public function reasonText($code, $iso = null)
    {
        switch ($code) {
            case 'split_unavailable':
                return $this->t('automatic split is not active on your Blokbay account yet', $iso);
            case 'main_wallet':
                return $this->t('the main wallet is not set in the payment settings', $iso);
            case 'too_many':
                return $this->t('more than 7 wallets in one order', $iso);
            case 'amount':
                return $this->t('the order is below 10 USD (or the equivalent)', $iso);
            case 'min':
            case 'rest':
                return $this->t('a share is below 1 USD (or the equivalent)', $iso);
            case 'one_wallet':
                return $this->t('the whole order goes to one wallet that is not the main wallet', $iso);
            case 'blocked':
                return $this->t('a wallet is blocked by the issuer of the coin', $iso);
        }

        return $this->t('the split was refused by Blokbay', $iso);
    }

    /**
     * Creates the Blokbay payment of an order (split or normal).
     *
     * @return array ['url' => string] or ['error' => string, 'refused' => bool]
     */
    public function startPayment(Order $order)
    {
        $currency = new Currency((int) $order->id_currency);
        $iso = strtoupper((string) $currency->iso_code);
        if (!BlokbayTicketsApi::supported($iso)) {
            return ['error' => 'currency', 'refused' => false];
        }
        $dec = self::decimals($iso);
        $total = BlokbayTicketsShares::to_minor($order->total_paid_tax_incl, $dec);
        $plan = $this->plan($total, $iso, $this->orderLines($order, $dec));
        $refuse = Configuration::get('BLOKBAYTICKETS_FALLBACK') === 'refuse';
        $reason = $plan['mode'] === 'manual' ? $plan['error'] : '';
        if ($plan['mode'] === 'split' && self::splitOff()) {
            $reason = 'split_unavailable';
        }
        $customer = new Customer((int) $order->id_customer);
        $amount = BlokbayTicketsApi::amount($order->total_paid_tax_incl, $iso);
        $fields = [
            'amount' => $amount,
            'currency' => $iso,
            'reference' => (string) $order->reference,
            'description' => sprintf($this->t('Tickets, order %s', Language::getIsoById((int) $order->id_lang)), $order->reference),
            'customer_email' => (string) $customer->email,
            'url_success' => $this->context->link->getPageLink('order-confirmation', true, (int) $order->id_lang, [
                'id_cart' => (int) $order->id_cart, 'id_module' => (int) $this->id, 'id_order' => (int) $order->id, 'key' => $customer->secure_key,
            ]),
            'url_cancel' => $this->context->link->getPageLink('order', true),
        ];
        if (!Validate::isEmail($fields['customer_email'])) {
            unset($fields['customer_email']);
        }
        $key = 'pstk-' . BlokbayTicketsApi::idempotencyKey($this->shopUid(), (int) $order->id, $order->reference, $amount, $iso);
        if ($plan['mode'] === 'split' && $reason === '') {
            $fields['split'] = self::apiSplit($plan, $dec);
            $res = $this->create($fields, substr($key, 0, 88) . '-' . substr(md5(json_encode($fields['split'])), 0, 10));
            if (!empty($res['ok'])) {
                Configuration::updateValue('BLOKBAYTICKETS_SPLIT_STATE', 'on');

                return $this->started($order, $res, $plan, '', $amount, $iso);
            }
            $reason = $res['error'];
            if ($reason === 'split_unavailable') {
                Configuration::updateValue('BLOKBAYTICKETS_SPLIT_OFF', time() + 3600);
                Configuration::updateValue('BLOKBAYTICKETS_SPLIT_STATE', 'off');
            }
            PrestaShopLogger::addLog('Blokbay tickets: order ' . (int) $order->id . ' not split: ' . $reason, 2, null, 'Order', (int) $order->id);
            unset($fields['split']);
            if (!in_array($reason, self::FALLBACK_ERRORS, true)) {
                return ['error' => $reason, 'refused' => false];
            }
        }
        if ($reason !== '' && $refuse) {
            return ['error' => $reason, 'refused' => true];
        }
        $res = $this->create($fields, $key);
        if (empty($res['ok'])) {
            return ['error' => $res['error'], 'refused' => false];
        }

        return $this->started($order, $res, $plan, $reason, $amount, $iso);
    }

    /**
     * Calls the API; on a reused payment that does not match (or is no longer open), creates a new one.
     */
    private function create(array $fields, $key)
    {
        $api = $this->api();
        $res = $api->createPayment($fields, $key);
        if (!empty($res['id']) && (!$this->matches($res, $fields) || (isset($res['status']) && $res['status'] !== 'pending'))) {
            $res = $api->createPayment($fields, substr($key, 0, 80) . '-' . bin2hex(random_bytes(6)));
        }
        $url = BlokbayTicketsBridge::paymentPageUrl(isset($res['url']) ? $res['url'] : '');
        if (empty($res['id']) || !BlokbayTicketsBridge::validPaymentId($res['id']) || $url === '' || !$this->matches($res, $fields)) {
            return ['ok' => false, 'error' => isset($res['error']) && is_string($res['error']) ? preg_replace('/[^a-z0-9_]/', '', strtolower($res['error'])) : 'error'];
        }

        return ['ok' => true, 'id' => $res['id'], 'url' => $url];
    }

    /**
     * Stores the payment with the plan of the order; when the order is not split, a private message lists the parts to pay by hand.
     */
    private function started(Order $order, array $res, array $plan, $reason, $amount, $iso)
    {
        $dec = self::decimals($iso);
        $split = $plan['mode'] === 'split' && $reason === '';
        $stored = self::storedPlan($plan, $dec, $split, $reason, $this->mainWallet());
        BlokbayTicketsStore::addPayment($res['id'], (int) $order->id, $amount, $iso, $stored);
        if ($reason !== '' && $stored['recipients']) {
            $lang = Language::getIsoById((int) Configuration::get('PS_LANG_DEFAULT'));
            $this->privateNote($order, sprintf($this->t('Blokbay Crypto Tickets: this order is not split automatically (%1$s). The payment goes in full to the wallet of your Blokbay account; pay these parts yourself: %2$s', $lang), $this->reasonText($reason, $lang), $this->partsText($stored, $iso, $lang)));
        }

        return ['url' => $res['url'], 'id' => $res['id'], 'mode' => $stored['mode'], 'reason' => $reason];
    }

    /**
     * Plan as stored: wallets are public addresses, names are those typed by the shop; no buyer data.
     */
    public static function storedPlan(array $plan, $dec, $split, $reason, $main)
    {
        $recipients = [];
        foreach ($plan['recipients'] as $r) {
            if (!$split && (BlokbayTicketsShares::same($r['wallet'], $main) || $r['wallet'] === BlokbayTicketsShares::MAIN)) {
                continue; // Not split: the main wallet part is the payment itself.
            }
            $recipients[] = [
                'wallet' => $r['wallet'],
                'name' => $r['name'],
                'rest' => $split && $r['rest'],
                'amount' => $split && $r['rest'] ? null : BlokbayTicketsShares::minor_str($r['net'], $dec),
            ];
        }
        $events = [];
        foreach ($plan['events'] as $key => $e) {
            $parts = [];
            foreach ($e['parts'] as $p) {
                $parts[] = ['wallet' => $p['wallet'] === BlokbayTicketsShares::MAIN ? '' : $p['wallet'], 'name' => $p['name'], 'net' => (int) $p['net']];
            }
            $events[(string) $key] = ['name' => $e['name'], 'qty' => (int) $e['qty'], 'gross' => (int) $e['gross'], 'ticket' => !empty($e['ticket']), 'parts' => $parts];
        }

        return ['mode' => $split ? 'split' : 'single', 'reason' => (string) $reason, 'recipients' => $recipients, 'events' => $events, 'decimals' => (int) $dec];
    }

    /**
     * Recipients of a Blokbay payment (field "split" of the API and of webhooks): lowercase wallet => amount ('' for the rest).
     * Null when the payment is not a split payment.
     */
    public static function paymentRecipients($raw)
    {
        if (!is_array($raw) || !isset($raw['kind'], $raw['split']) || $raw['kind'] !== 'split' || !is_array($raw['split'])) {
            return null;
        }
        $out = [];
        foreach ($raw['split'] as $r) {
            $w = is_array($r) ? BlokbayTicketsWallet::normalize(isset($r['wallet']) ? $r['wallet'] : '') : '';
            if ($w === '') {
                return null;
            }
            $out[strtolower($w)] = !empty($r['rest']) ? '' : (isset($r['amount']) && is_scalar($r['amount']) ? (string) $r['amount'] : 'x');
        }

        return $out;
    }

    private static function sentRecipients(array $split)
    {
        $out = [];
        foreach ($split as $r) {
            $out[strtolower($r['wallet'])] = !empty($r['rest']) ? '' : (string) $r['amount'];
        }

        return $out;
    }

    private static function storedRecipients(array $stored)
    {
        $out = [];
        foreach (isset($stored['recipients']) && is_array($stored['recipients']) ? $stored['recipients'] : [] as $r) {
            $out[strtolower((string) $r['wallet'])] = !empty($r['rest']) ? '' : (string) $r['amount'];
        }

        return $out;
    }

    /**
     * True when a payment returned by the API belongs to the order: same reference, amount and currency; for a split payment the
     * same recipients with the same amounts, for a normal payment no split at all.
     */
    public function matches(array $p, array $fields)
    {
        if (!BlokbayTicketsApi::matchesOrder($p, $fields['reference'], $fields['amount'], $fields['currency'])) {
            return false;
        }
        $got = self::paymentRecipients($p);
        if (empty($fields['split'])) {
            return $got === null;
        }
        if ($got === null) {
            return false;
        }
        $want = self::sentRecipients($fields['split']);
        ksort($got);
        ksort($want);

        return $got === $want;
    }

    /* Payment received */

    /**
     * Applies a Blokbay payment of this module (webhook or check on the confirmation page).
     */
    public function applyPayment(array $p)
    {
        if (empty($p['id']) || !is_string($p['id'])) {
            return 'no payment';
        }
        $row = BlokbayTicketsStore::payment($p['id']);
        if (!$row) {
            return 'unknown payment';
        }
        $order = new Order((int) $row['id_order']);
        if (!Validate::isLoadedObject($order) || !is_array($row['plan'])) {
            return 'unknown order';
        }
        BlokbayTicketsBridge::prepareContext($order);
        $stored = $row['plan'];
        $status = isset($p['status']) ? $p['status'] : '';
        $lang = Language::getIsoById((int) Configuration::get('PS_LANG_DEFAULT'));
        if ($status === 'paid') {
            $ok = BlokbayTicketsApi::matchesOrder($p, $order->reference, $row['amount'], $row['currency']);
            if ($ok) {
                $got = self::paymentRecipients($p);
                if ($stored['mode'] === 'split') {
                    $want = self::storedRecipients($stored);
                    if (is_array($got)) {
                        ksort($got);
                    }
                    ksort($want);
                    $ok = $got === $want;
                } else {
                    $ok = $got === null;
                }
            }
            if (!$ok) {
                $this->privateNote($order, $this->t('Blokbay Crypto Tickets: the payment does not match this order (amount or wallets). Check it in your Blokbay account; the order was not changed.', $lang));

                return 'mismatch';
            }
            if (!BlokbayTicketsStore::markPaid($p['id']) || $order->hasBeenPaid()) {
                return 'already paid';
            }
            $tx = isset($p['tx']) && is_string($p['tx']) ? $p['tx'] : '';
            $coin = isset($p['coin']) && is_string($p['coin']) ? $p['coin'] : '';
            $network = isset($p['network']) && is_string($p['network']) ? $p['network'] : '';
            if ($stored['mode'] === 'split') {
                $this->privateNote($order, sprintf($this->t('Blokbay Crypto Tickets: paid in %1$s on %2$s, transaction %3$s. Shares paid to: %4$s', $lang), $coin, $network, $tx, $this->partsText($stored, $row['currency'], $lang)));
            } else {
                $this->privateNote($order, sprintf($this->t('Blokbay Crypto Tickets: paid in %1$s on %2$s, transaction %3$s.', $lang), $coin, $network, $tx));
            }
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_PAYMENT'), $order, true);
            $history->addWithemail();
            $order = new Order((int) $order->id);
            $payments = $order->getOrderPaymentCollection();
            $first = count($payments) ? $payments->getFirst() : false;
            if ($first instanceof OrderPayment && $tx !== '') {
                $first->transaction_id = Tools::substr($tx, 0, 254);
                $first->update();
            }

            return 'paid';
        }
        if ($status === 'expired' && !$order->hasBeenPaid() && (int) $order->getCurrentState() === (int) Configuration::get('BLOKBAYTICKETS_OS_AWAITING')) {
            $history = new OrderHistory();
            $history->id_order = (int) $order->id;
            $history->changeIdOrderState((int) Configuration::get('PS_OS_CANCELED'), $order);
            $history->add();
            $this->privateNote($order, $this->t('Blokbay Crypto Tickets: the crypto payment was not made in time.', $lang));

            return 'expired';
        }

        return 'ok';
    }

    /**
     * Wallets and amounts as one line of text.
     */
    public function partsText(array $stored, $currency, $iso = null)
    {
        $out = [];
        foreach ($stored['recipients'] as $r) {
            $who = (string) $r['name'] !== '' ? $r['name'] . ' ' : '';
            $short = Tools::substr($r['wallet'], 0, 6) . '...' . Tools::substr($r['wallet'], -4);
            $out[] = $who . '(' . $short . '): ' . (!empty($r['rest']) ? $this->t('the rest, minus the 1% fee', $iso) : $r['amount'] . ' ' . $currency);
        }

        return implode('; ', $out);
    }

    public function privateNote(Order $order, $text)
    {
        $msg = new Message();
        $msg->message = Tools::substr(strip_tags((string) $text), 0, 1600);
        $msg->id_order = (int) $order->id;
        $msg->id_cart = (int) $order->id_cart;
        $msg->id_customer = (int) $order->id_customer;
        $msg->private = true;

        return $msg->add();
    }

    /* Webhook */

    public function handleWebhook($raw, $signature, $shared = false, $now = null)
    {
        $v = BlokbayTicketsBridge::verify($raw, $signature, self::PREFIX, $now);
        if (!$v['ok']) {
            return $shared ? null : [400, $v['error']];
        }
        Configuration::updateValue(self::PREFIX . '_WEBHOOK_SEEN', (string) time());
        if ($v['event']['type'] === 'ping') {
            return $shared ? null : [200, 'pong'];
        }
        if (empty($v['payment']['id'])) {
            return $shared ? null : [200, 'ok'];
        }
        $res = $this->applyPayment($v['payment']);
        if ($shared && $res === 'unknown payment') {
            return null;
        }

        return [200, $res];
    }

    public function hookActionDispatcher($params)
    {
        $class = isset($params['controller_class']) ? (string) $params['controller_class'] : '';
        if (!$this->active || empty($params['is_module']) || !BlokbayTicketsBridge::isBlokbayWebhook($class)
            || strcasecmp($class, 'BlokbayticketsWebhookModuleFrontController') === 0 || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        // Applied when that page has been built (PrestaShop needs its services to change orders and send emails).
        register_shutdown_function([$this, 'sharedWebhook'], BlokbayTicketsBridge::rawBody(), BlokbayTicketsBridge::signatureHeader());
    }

    /**
     * @internal called at the end of a request to the webhook address of another Blokbay module
     */
    public function sharedWebhook($raw, $signature)
    {
        try {
            $this->handleWebhook($raw, $signature, true);
        } catch (Throwable $e) {
            PrestaShopLogger::addLog('Blokbay tickets webhook: ' . $e->getMessage(), 3);
        }
    }

    public function hookDisplayPaymentReturn($params)
    {
        $order = isset($params['order']) ? $params['order'] : null;
        if (!$this->active || !($order instanceof Order) || $order->module !== $this->name || $order->hasBeenPaid()) {
            return '';
        }
        $row = BlokbayTicketsStore::lastPaymentOf((int) $order->id);
        if ($row && BlokbayTicketsBridge::validPaymentId($row['payment_id'])) {
            $p = $this->api()->getPayment($row['payment_id']);
            if (isset($p['id']) && $p['id'] === $row['payment_id']) {
                $this->applyPayment($p);
            }
        }

        return '';
    }

    /* Back office */

    /**
     * Shares of the order on the order page of the back office.
     */
    public function hookDisplayAdminOrderMain($params)
    {
        $id = isset($params['id_order']) ? (int) $params['id_order'] : 0;
        $row = $id ? BlokbayTicketsStore::lastPaymentOf($id) : null;
        if (!$row || !is_array($row['plan'])) {
            return '';
        }
        $plan = $row['plan'];
        if ($plan['mode'] === 'split') {
            $title = $this->t('Split at the moment of payment:');
        } elseif ($plan['recipients']) {
            $title = sprintf($this->t('Not split automatically (%s): the payment went in full to the wallet of your Blokbay account. Pay these parts yourself:'), $this->reasonText($plan['reason']));
        } else {
            $title = $this->t('Paid in full to the wallet of your Blokbay account (no partners for these tickets).');
        }
        $parts = [];
        foreach ($plan['recipients'] as $r) {
            $parts[] = ['name' => $r['name'], 'wallet' => $r['wallet'], 'amount' => !empty($r['rest']) ? $this->t('the rest, minus the 1% fee') : $r['amount'] . ' ' . $row['currency']];
        }
        $this->context->smarty->assign(['bbt' => ['title' => $title, 'parts' => $parts, 'heading' => $this->t('Crypto tickets'), 'recipient' => $this->t('Recipient'), 'wallet' => $this->t('Wallet (EVM, 0x...)'), 'amount' => $this->t('Amount')]]);

        return $this->display(__FILE__, 'views/templates/admin/order.tpl');
    }

    public function hookDisplayAdminOrderLeft($params)
    {
        return version_compare(_PS_VERSION_, '1.7.7.0', '<') ? $this->hookDisplayAdminOrderMain($params) : '';
    }

    /**
     * Code of the problem of a wallet typed in the settings, as a text.
     */
    public function errorText($code)
    {
        switch ($code) {
            case 'wallet_empty':
                return $this->t('the wallet is missing.');
            case 'wallet_checksum':
                return $this->t('the wallet has a typing error (wrong checksum): copy it again from the wallet app.');
            case 'wallet_format':
            case 'wallet_zero':
                return $this->t('this is not an EVM wallet address (0x followed by 40 characters).');
            case 'duplicate':
                return $this->t('the same wallet appears twice.');
            case 'share':
                return $this->t('the share must be a percentage above 0 and below 100, with at most 2 decimals.');
            case 'sum':
                return $this->t('the shares of the partners add up to more than 100%.');
            case 'too_many':
                return $this->t('at most 6 partners besides the organizer.');
        }

        return $this->t('value not valid.');
    }

    /**
     * Saves the settings. Empty key fields keep the saved value.
     *
     * @return string[] errors
     */
    public function saveSettings(array $in)
    {
        $errors = [];
        foreach (['BLOKBAYTICKETS_SECRET_KEY', 'BLOKBAYTICKETS_PUBLIC_KEY', 'BLOKBAYTICKETS_WEBHOOK_SECRET'] as $key) {
            $value = BlokbayTicketsBridge::cleanKey(isset($in[$key]) ? $in[$key] : '');
            if ($value !== '' || $key === 'BLOKBAYTICKETS_PUBLIC_KEY') {
                Configuration::updateValue($key, $value);
            }
        }
        if (isset($in['BLOKBAYTICKETS_BASE_URL'])) {
            Configuration::updateValue('BLOKBAYTICKETS_BASE_URL', BlokbayTicketsBridge::cleanBaseUrl($in['BLOKBAYTICKETS_BASE_URL']));
        }
        if (isset($in['BLOKBAYTICKETS_MAIN_WALLET'])) {
            $raw = trim((string) $in['BLOKBAYTICKETS_MAIN_WALLET']);
            $w = $raw === '' ? '' : BlokbayTicketsWallet::normalize($raw);
            if ($raw !== '' && $w === '') {
                $errors[] = $this->t('Main wallet') . ': ' . $this->errorText('wallet_' . BlokbayTicketsWallet::problem($raw));
            } else {
                Configuration::updateValue('BLOKBAYTICKETS_MAIN_WALLET', $w);
            }
        }
        if (isset($in['BLOKBAYTICKETS_MAIN_NAME'])) {
            Configuration::updateValue('BLOKBAYTICKETS_MAIN_NAME', BlokbayTicketsShares::clean_name($in['BLOKBAYTICKETS_MAIN_NAME']));
        }
        if (isset($in['BLOKBAYTICKETS_FALLBACK'])) {
            Configuration::updateValue('BLOKBAYTICKETS_FALLBACK', $in['BLOKBAYTICKETS_FALLBACK'] === 'refuse' ? 'refuse' : 'single');
        }
        Configuration::updateValue('BLOKBAYTICKETS_SPLIT_OFF', 0); // Checked again at the next split order.

        return $errors;
    }

    /**
     * Saves the shares of a ticket or event product.
     *
     * @param array $in id_product, event_name, organizer_name, organizer_wallet, partners (list of name, wallet, share)
     *
     * @return string[] errors (empty when saved)
     */
    public function saveEvent(array $in)
    {
        $id = isset($in['id_product']) ? (int) $in['id_product'] : 0;
        $product = new Product($id);
        if (!$id || !Validate::isLoadedObject($product)) {
            return [$this->t('Product not found.')];
        }
        $res = BlokbayTicketsShares::normalize([
            'organizer_name' => isset($in['organizer_name']) ? (string) $in['organizer_name'] : '',
            'organizer_wallet' => isset($in['organizer_wallet']) ? (string) $in['organizer_wallet'] : '',
            'partners' => isset($in['partners']) && is_array($in['partners']) ? $in['partners'] : [],
        ]);
        if ($res['errors']) {
            $out = [];
            foreach ($res['errors'] as $e) {
                $who = $e['row'] === 0 ? $this->t('Organizer') : sprintf($this->t('Partner %d'), $e['row']);
                $out[] = $who . ': ' . $this->errorText($e['code']);
            }

            return $out;
        }
        BlokbayTicketsStore::saveEvent($id, BlokbayTicketsShares::clean_name(isset($in['event_name']) ? $in['event_name'] : ''), $res['config']);

        return [];
    }

    /**
     * Adds the parts of one stored plan to the summary per event (same rules as the WooCommerce plugin).
     */
    public static function addToSummary(array &$sum, array $stored, $currency, $main)
    {
        $split = isset($stored['mode']) && $stored['mode'] === 'split';
        foreach (isset($stored['events']) && is_array($stored['events']) ? $stored['events'] : [] as $key => $e) {
            if (empty($e['ticket'])) {
                continue;
            }
            if (!isset($sum[$currency][$key])) {
                $sum[$currency][$key] = ['name' => (string) $e['name'], 'qty' => 0, 'gross' => 0, 'orders' => 0, 'parts' => []];
            }
            $row = &$sum[$currency][$key];
            $row['qty'] += (int) $e['qty'];
            $row['gross'] += (int) $e['gross'];
            ++$row['orders'];
            foreach (isset($e['parts']) && is_array($e['parts']) ? $e['parts'] : [] as $p) {
                $isMain = (string) $p['wallet'] === '' || BlokbayTicketsShares::same($p['wallet'], $main);
                $wk = $isMain ? '' : strtolower((string) $p['wallet']);
                if (!isset($row['parts'][$wk])) {
                    $row['parts'][$wk] = ['wallet' => $isMain ? '' : (string) $p['wallet'], 'name' => (string) $p['name'], 'auto' => 0, 'manual' => 0];
                }
                if ($split || $isMain) {
                    $row['parts'][$wk]['auto'] += (int) $p['net'];
                } else {
                    $row['parts'][$wk]['manual'] += (int) $p['net'];
                }
            }
            unset($row);
        }
    }

    /**
     * Summary per event of the paid orders since a date.
     */
    public function summary($since)
    {
        $sum = [];
        $rows = BlokbayTicketsStore::paidSince($since, self::SUMMARY_LIMIT);
        foreach ($rows as $r) {
            self::addToSummary($sum, $r['plan'], $r['currency'], $this->mainWallet());
        }

        return ['sum' => $sum, 'capped' => count($rows) >= self::SUMMARY_LIMIT];
    }

    public function getContent()
    {
        BlokbayTicketsBridge::connectActions($this, self::PREFIX, 'prestashop-tickets');
        $out = '';
        $adminUrl = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules');
        $editing = null;
        if (Tools::isSubmit('submitBlokbaytickets')) {
            $errors = $this->saveSettings($_POST);
            $out .= $errors ? $this->displayError(implode('<br>', array_map('htmlspecialchars', $errors))) : $this->displayConfirmation($this->t('Settings saved.'));
        } elseif (Tools::isSubmit('submitBlokbayticketsEvent')) {
            $in = [
                'id_product' => (int) Tools::getValue('id_product'),
                'event_name' => (string) Tools::getValue('event_name'),
                'organizer_name' => (string) Tools::getValue('organizer_name'),
                'organizer_wallet' => (string) Tools::getValue('organizer_wallet'),
                'partners' => [],
            ];
            for ($i = 1; $i <= BlokbayTicketsShares::MAX_PARTNERS; ++$i) {
                $in['partners'][] = ['name' => (string) Tools::getValue('p' . $i . '_name'), 'wallet' => (string) Tools::getValue('p' . $i . '_wallet'), 'share' => (string) Tools::getValue('p' . $i . '_share')];
            }
            $errors = $this->saveEvent($in);
            if ($errors) {
                $out .= $this->displayError($this->t('Crypto ticket split: the shares were not saved.') . '<br>' . implode('<br>', array_map('htmlspecialchars', $errors)));
                $editing = $in;
            } else {
                $out .= $this->displayConfirmation($this->t('Settings saved.'));
            }
        } elseif (Tools::isSubmit('deleteBlokbayticketsEvent')) {
            BlokbayTicketsStore::deleteEvent((int) Tools::getValue('id_product'));
            $out .= $this->displayConfirmation($this->t('Settings saved.'));
        }
        if ($editing === null && (int) Tools::getValue('edit_product')) {
            $ev = BlokbayTicketsStore::event((int) Tools::getValue('edit_product'));
            if ($ev && $ev['config']) {
                $editing = ['id_product' => $ev['id_product'], 'event_name' => $ev['event_name'], 'organizer_name' => $ev['config']['organizer_name'], 'organizer_wallet' => $ev['config']['organizer_wallet'], 'partners' => []];
                foreach ($ev['config']['partners'] as $p) {
                    $editing['partners'][] = ['name' => $p['name'], 'wallet' => $p['wallet'], 'share' => BlokbayTicketsShares::pct($p['bps'])];
                }
            }
        }
        $default = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
        if (Validate::isLoadedObject($default) && !BlokbayTicketsApi::supported($default->iso_code)) {
            $out .= $this->displayWarning(sprintf($this->t('Blokbay accepts prices in %2$s. This store works in %1$s, so the payment method stays hidden at checkout.'), $default->iso_code, implode(', ', array_keys(BlokbayTicketsApi::CURRENCIES))));
        }
        if (Configuration::get('BLOKBAYTICKETS_SPLIT_STATE') === 'off') {
            $out .= $this->displayWarning($this->t('Automatic split is not active on your Blokbay account yet: orders are paid in full to the wallet of your Blokbay account and each order lists the parts you have to pay yourself. You can set the shares now; they are used as soon as the split is active.'));
        }
        $out .= BlokbayTicketsBridge::connectHtml($this, self::PREFIX);
        if ($this->mainWallet() === '') {
            $out .= $this->displayWarning($this->t('Main wallet') . ': ' . $this->t('the main wallet is not set in the payment settings'));
        }
        $webhook = $this->context->link->getModuleLink($this->name, 'webhook', [], true);
        $gatewayWebhook = Module::isInstalled('blokbay') ? $this->context->link->getModuleLink('blokbay', 'webhook', [], true) : '';
        $form = ['form' => [
            'legend' => ['title' => $this->t('Settings')],
            'description' => ($gatewayWebhook !== ''
                ? sprintf($this->t('One webhook URL per Blokbay account: keep the URL of the Blokbay crypto payments module (%s). Payments of this module are read from it too.'), $gatewayWebhook)
                : sprintf($this->t('In Blokbay (Payments on your site) set the webhook URL to: %s'), $webhook))
                . ' ' . $this->t('Pricing: 1% per payment, no fixed costs. Every wallet receives its share minus the same 1%. Split payments are made in USDC or USDT on EVM networks; orders without partners can also be paid in the other coins enabled on your Blokbay account.'),
            'input' => [
                ['type' => 'text', 'label' => $this->t('Main wallet'), 'name' => 'BLOKBAYTICKETS_MAIN_WALLET', 'desc' => $this->t('Your EVM wallet (0x...), best the same one set in your Blokbay account. It receives the organizer share when an event has no organizer wallet, plus shipping, fees and products without shares.')],
                ['type' => 'text', 'label' => $this->t('Name of the main wallet'), 'name' => 'BLOKBAYTICKETS_MAIN_NAME'],
                ['type' => 'select', 'label' => $this->t('When an order cannot be split automatically'), 'name' => 'BLOKBAYTICKETS_FALLBACK', 'desc' => $this->t('For example: split not active on the account yet, an order below 10 USD, a share below 1 USD, or more than 7 wallets in one cart.'),
                    'options' => ['query' => [
                        ['id' => 'single', 'name' => $this->t('Take the payment in full to the wallet of my Blokbay account and list the parts to pay in the order')],
                        ['id' => 'refuse', 'name' => $this->t('Do not offer this payment method for that order')],
                    ], 'id' => 'id', 'name' => 'name']],
            ],
            'submit' => ['title' => $this->t('Save')],
        ]];
        list($advancedTitle, $advancedNote) = BlokbayTicketsBridge::connectCore(self::PREFIX)->advanced();
        $formKeys = ['form' => [
            'legend' => ['title' => $advancedTitle],
            'description' => $advancedNote,
            'input' => [
                ['type' => 'text', 'label' => $this->t('Secret key'), 'name' => 'BLOKBAYTICKETS_SECRET_KEY', 'desc' => $this->t('Leave the three keys empty to use the keys already saved in the Blokbay crypto payments module.')],
                ['type' => 'text', 'label' => $this->t('Public key'), 'name' => 'BLOKBAYTICKETS_PUBLIC_KEY'],
                ['type' => 'text', 'label' => $this->t('Webhook signing secret'), 'name' => 'BLOKBAYTICKETS_WEBHOOK_SECRET', 'desc' => $this->t('Saved. Leave empty to keep it.')],
                ['type' => 'text', 'label' => $this->t('API address'), 'name' => 'BLOKBAYTICKETS_BASE_URL', 'desc' => $this->t('Leave as it is.')],
            ],
            'submit' => ['title' => $this->t('Save')],
        ]];
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->submit_action = 'submitBlokbaytickets';
        $helper->currentIndex = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->fields_value = [
            'BLOKBAYTICKETS_SECRET_KEY' => '',
            'BLOKBAYTICKETS_WEBHOOK_SECRET' => '',
            'BLOKBAYTICKETS_PUBLIC_KEY' => (string) Configuration::get('BLOKBAYTICKETS_PUBLIC_KEY'),
            'BLOKBAYTICKETS_BASE_URL' => BlokbayTicketsBridge::cleanBaseUrl((string) Configuration::get('BLOKBAYTICKETS_BASE_URL')),
            'BLOKBAYTICKETS_MAIN_WALLET' => $this->mainWallet(),
            'BLOKBAYTICKETS_MAIN_NAME' => (string) Configuration::get('BLOKBAYTICKETS_MAIN_NAME'),
            'BLOKBAYTICKETS_FALLBACK' => Configuration::get('BLOKBAYTICKETS_FALLBACK') === 'refuse' ? 'refuse' : 'single',
        ];
        $events = [];
        foreach (BlokbayTicketsStore::events() as $ev) {
            if (!$ev || !$ev['config']) {
                continue;
            }
            $shares = [];
            foreach (BlokbayTicketsShares::event_recipients($ev['config'], $this->mainWallet(), (string) Configuration::get('BLOKBAYTICKETS_MAIN_NAME')) as $r) {
                $shares[] = ($r['name'] !== '' ? $r['name'] : ($r['organizer'] ? $this->t('Organizer') : '')) . ' ' . ($r['wallet'] !== '' ? Tools::substr($r['wallet'], 0, 6) . '...' . Tools::substr($r['wallet'], -4) : '') . ': ' . ($r['organizer'] ? sprintf($this->t('%s%% (the rest)'), BlokbayTicketsShares::pct($r['bps'])) : BlokbayTicketsShares::pct($r['bps']) . '%');
            }
            $events[] = ['id_product' => $ev['id_product'], 'product' => Product::getProductName($ev['id_product']), 'event' => $ev['event_name'], 'shares' => implode(' | ', $shares)];
        }
        $periods = ['30' => $this->t('Last 30 days'), '90' => $this->t('Last 90 days'), '365' => $this->t('Last 12 months'), 'all' => $this->t('All')];
        $period = (string) Tools::getValue('bbt_period', '30');
        $period = isset($periods[$period]) ? $period : '30';
        $summary = $this->summary($period === 'all' ? 0 : time() - (int) $period * 86400);
        $report = [];
        foreach ($summary['sum'] as $cur => $evs) {
            $dec = self::decimals($cur);
            foreach ($evs as $e) {
                $parts = [];
                foreach ($e['parts'] as $p) {
                    $who = $p['name'] !== '' ? $p['name'] : ($p['wallet'] === '' ? $this->t('Main wallet') : '');
                    $txt = [];
                    if ($p['auto']) {
                        $txt[] = sprintf($this->t('%s paid on payment'), BlokbayTicketsShares::minor_str($p['auto'], $dec) . ' ' . $cur);
                    }
                    if ($p['manual']) {
                        $txt[] = sprintf($this->t('%s to pay yourself'), BlokbayTicketsShares::minor_str($p['manual'], $dec) . ' ' . $cur);
                    }
                    $parts[] = trim($who . ' ' . ($p['wallet'] !== '' ? '(' . Tools::substr($p['wallet'], 0, 6) . '...' . Tools::substr($p['wallet'], -4) . ')' : '')) . ': ' . implode(', ', $txt);
                }
                $report[] = ['event' => $e['name'], 'qty' => $e['qty'], 'orders' => $e['orders'], 'revenue' => BlokbayTicketsShares::minor_str($e['gross'], $dec) . ' ' . $cur, 'parts' => $parts];
            }
        }
        $partners = [];
        for ($i = 1; $i <= BlokbayTicketsShares::MAX_PARTNERS; ++$i) {
            $p = $editing && isset($editing['partners'][$i - 1]) ? $editing['partners'][$i - 1] : ['name' => '', 'wallet' => '', 'share' => ''];
            $partners[] = ['i' => $i, 'label' => sprintf($this->t('Partner %d (venue, co-organizer, artist...)'), $i), 'name' => $p['name'], 'wallet' => $p['wallet'], 'share' => $p['share']];
        }
        $this->context->smarty->assign(['bbt' => [
            'url' => $adminUrl,
            'editing' => $editing ?: ['id_product' => '', 'event_name' => '', 'organizer_name' => '', 'organizer_wallet' => ''],
            'partners' => $partners,
            'events' => $events,
            'report' => $report,
            'capped' => $summary['capped'] ? sprintf($this->t('Only the latest %d orders are counted: choose a shorter period.'), self::SUMMARY_LIMIT) : '',
            'periods' => $periods,
            'period' => $period,
            't' => [
                'shares' => $this->t('Crypto ticket split'),
                'intro' => $this->t('Each ticket sold is split at the moment of payment: every wallet receives its share straight away, minus the same 1% Blokbay fee. The organizer receives what the partners leave. Leave everything empty to receive the whole price in the main wallet.'),
                'limits' => $this->t('Up to 7 wallets per payment, the organizer included. Use USDC/USDT wallets on EVM networks (Ethereum, Polygon, BNB Chain, Base, Arbitrum): the same address receives on every network. Shares are percentages of the ticket price with at most 2 decimals; together they cannot exceed 100%.'),
                'product_id' => $this->t('Product ID'),
                'product' => $this->t('Product'),
                'event' => $this->t('Event'),
                'event_help' => $this->t('Optional. Products with the same event name are counted together in the summary (for example the standard and the VIP ticket of one concert).'),
                'organizer' => $this->t('Organizer'),
                'name' => $this->t('Name'),
                'wallet' => $this->t('Wallet (EVM, 0x...)'),
                'empty_main' => $this->t('Empty = main wallet of the store'),
                'share' => $this->t('Share (%)'),
                'save' => $this->t('Save'),
                'edit' => $this->t('Edit'),
                'remove' => $this->t('Remove'),
                'events' => $this->t('Shares'),
                'none_events' => $this->t('No ticket or event product has shares yet.'),
                'summary' => $this->t('Crypto tickets: revenue and shares per event'),
                'summary_help' => $this->t('Paid orders of the "Crypto tickets" payment method. Shares are net of the 1% fee. "Paid on payment" went straight to the wallet when the buyer paid; "To pay yourself" was received in full by the wallet of your Blokbay account because the order could not be split.'),
                'period' => $this->t('Period'),
                'show' => $this->t('Show'),
                'none' => $this->t('No paid ticket orders in this period yet.'),
                'tickets' => $this->t('Tickets'),
                'orders' => $this->t('Orders'),
                'revenue' => $this->t('Revenue'),
            ],
        ]]);

        return $out . $helper->generateForm([$form, $formKeys]) . $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }
}
