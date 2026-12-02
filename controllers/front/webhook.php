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
 * Webhook address of this module (POST, JSON, header Blokbay-Signature), for shops without the Blokbay payment module.
 * With the Blokbay payment module keep its webhook URL in Blokbay: payments of this module are read from it too.
 * The request comes from the Blokbay server and is authenticated by the HMAC signature.
 */
class BlokbayticketsWebhookModuleFrontController extends ModuleFrontController
{
    /** @var Blokbaytickets */
    public $module;

    public $ssl = true;

    public function postProcess()
    {
        list($code, $message) = $this->module->handleWebhook(BlokbayTicketsBridge::rawBody(), BlokbayTicketsBridge::signatureHeader());
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        $this->ajaxRender($message);
        exit;
    }
}
