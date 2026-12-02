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
 * Tables of the module: shares of each ticket or event product, Blokbay payments with the plan of each order.
 */
class BlokbayTicketsStore
{
    public static function t($name)
    {
        return '`' . _DB_PREFIX_ . $name . '`';
    }

    public static function install()
    {
        $engine = _MYSQL_ENGINE_;
        foreach ([
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaytickets_event') . ' (
                `id_product` INT UNSIGNED NOT NULL PRIMARY KEY,
                `event_name` VARCHAR(128) NOT NULL DEFAULT \'\',
                `config` TEXT NOT NULL,
                `date_upd` DATETIME NOT NULL
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
            'CREATE TABLE IF NOT EXISTS ' . self::t('blokbaytickets_payment') . ' (
                `payment_id` VARCHAR(64) NOT NULL PRIMARY KEY,
                `id_order` INT UNSIGNED NOT NULL,
                `amount` VARCHAR(32) NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `mode` VARCHAR(8) NOT NULL,
                `plan` MEDIUMTEXT NOT NULL,
                `paid` INT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL,
                KEY `id_order` (`id_order`),
                KEY `paid` (`paid`)
            ) ENGINE=' . $engine . ' DEFAULT CHARSET=utf8mb4',
        ] as $q) {
            if (!Db::getInstance()->execute($q)) {
                return false;
            }
        }

        return true;
    }

    public static function uninstall()
    {
        Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::t('blokbaytickets_event'));
        Db::getInstance()->execute('DROP TABLE IF EXISTS ' . self::t('blokbaytickets_payment'));

        return true;
    }

    /**
     * Saved shares of a product, or null.
     *
     * @return array|null ['id_product', 'event_name', 'config']
     */
    public static function event($idProduct)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaytickets_event') . ' WHERE `id_product` = ' . (int) $idProduct);
        if (!$row) {
            return null;
        }
        $cfg = json_decode((string) $row['config'], true);

        return ['id_product' => (int) $row['id_product'], 'event_name' => (string) $row['event_name'], 'config' => is_array($cfg) ? $cfg : null];
    }

    public static function events()
    {
        $rows = Db::getInstance()->executeS('SELECT `id_product` FROM ' . self::t('blokbaytickets_event') . ' ORDER BY `event_name`, `id_product`');
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $out[] = self::event((int) $r['id_product']);
        }

        return $out;
    }

    public static function saveEvent($idProduct, $eventName, array $config)
    {
        return Db::getInstance()->insert('blokbaytickets_event', [
            'id_product' => (int) $idProduct,
            'event_name' => pSQL($eventName),
            'config' => pSQL(json_encode($config), true),
            'date_upd' => date('Y-m-d H:i:s'),
        ], false, true, Db::REPLACE);
    }

    public static function deleteEvent($idProduct)
    {
        return Db::getInstance()->delete('blokbaytickets_event', '`id_product` = ' . (int) $idProduct);
    }

    public static function addPayment($paymentId, $idOrder, $amount, $currency, array $stored)
    {
        return Db::getInstance()->insert('blokbaytickets_payment', [
            'payment_id' => pSQL($paymentId),
            'id_order' => (int) $idOrder,
            'amount' => pSQL($amount),
            'currency' => pSQL($currency),
            'mode' => pSQL($stored['mode']),
            'plan' => pSQL(json_encode($stored), true),
            'paid' => 0,
            'created_at' => date('Y-m-d H:i:s'),
        ], false, true, Db::REPLACE);
    }

    public static function payment($paymentId)
    {
        $row = Db::getInstance()->getRow('SELECT * FROM ' . self::t('blokbaytickets_payment') . ' WHERE `payment_id` = \'' . pSQL((string) $paymentId) . '\'');
        if (!$row) {
            return null;
        }
        $plan = json_decode((string) $row['plan'], true);
        $row['plan'] = is_array($plan) ? $plan : null;

        return $row;
    }

    public static function lastPaymentOf($idOrder)
    {
        return self::payment((string) Db::getInstance()->getValue('SELECT `payment_id` FROM ' . self::t('blokbaytickets_payment') . ' WHERE `id_order` = ' . (int) $idOrder . ' ORDER BY `created_at` DESC, `payment_id` DESC'));
    }

    public static function markPaid($paymentId)
    {
        Db::getInstance()->update('blokbaytickets_payment', ['paid' => time()], '`payment_id` = \'' . pSQL((string) $paymentId) . '\' AND `paid` = 0');

        return Db::getInstance()->Affected_Rows() > 0;
    }

    /**
     * Stored plans and currencies of the paid payments since a date (0 = all), newest first.
     */
    public static function paidSince($since, $limit)
    {
        $rows = Db::getInstance()->executeS('SELECT `currency`, `plan` FROM ' . self::t('blokbaytickets_payment') . ' WHERE `paid` > ' . (int) $since . ' ORDER BY `paid` DESC LIMIT ' . (int) $limit);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $plan = json_decode((string) $r['plan'], true);
            if (is_array($plan)) {
                $out[] = ['currency' => (string) $r['currency'], 'plan' => $plan];
            }
        }

        return $out;
    }
}
