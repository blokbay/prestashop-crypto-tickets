<?php

/**
 * Blokbay Crypto Tickets and Revenue Split for PrestaShop.
 *
 * @author    Blokbay <mail@blokbay.com>
 * @copyright 2026 Blokbay
 * @license   https://opensource.org/licenses/MIT MIT License
 */
if (!defined('_PS_VERSION_') && !defined('BLOKBAY_TEST')) {
    exit;
}

/**
 * Shares and order plans.
 */
class BlokbayTicketsShares
{
    /**
     * Maximum number of wallets in one payment (the organizer or main wallet plus 6 partners): limit of the public split contract.
     */
    public const MAX_RECIPIENTS = 7;

    /**
     * Partners per event besides the organizer.
     */
    public const MAX_PARTNERS = 6;

    /**
     * Blokbay fee on the net amount, in basis points: 101 / 10101 of the price paid = 1.00%.
     */
    public const FEE_BPS = 101;

    /**
     * Placeholder for the main wallet of the store while it is not set (never sent to the API).
     */
    public const MAIN = 'main';

    /**
     * Smallest part a partner can receive in one payment (about 1 USD), in minor units of each currency. Checked again by the API.
     */
    public const MIN_PART = [
        'USD' => 100,
        'EUR' => 100,
        'GBP' => 100,
        'CHF' => 100,
        'JPY' => 200,
        'CAD' => 200,
        'AUD' => 200,
        'SGD' => 200,
        'HKD' => 1000,
        'AED' => 400,
    ];

    /**
     * Smallest order that can be split automatically (about 10 USD), in minor units. Checked again by the API.
     */
    public const MIN_TOTAL = [
        'USD' => 1000,
        'EUR' => 1000,
        'GBP' => 1000,
        'CHF' => 1000,
        'JPY' => 1700,
        'CAD' => 1500,
        'AUD' => 1700,
        'SGD' => 1500,
        'HKD' => 8000,
        'AED' => 3700,
    ];

    /**
     * Percentage typed by a person ("30", "12.5", "7,25") in basis points (3000, 1250, 725), or 0 when not valid.
     * Accepted: more than 0 and at most 100, with at most 2 decimals.
     *
     * @param mixed $value percentage
     *
     * @return int
     */
    public static function bps($value)
    {
        $s = trim(str_replace(',', '.', is_scalar($value) ? (string) $value : ''));
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $s, $m)) {
            return 0;
        }
        $bps = (int) $m[1] * 100 + (int) str_pad(isset($m[2]) ? $m[2] : '', 2, '0');

        return ($bps > 0 && $bps <= 10000) ? $bps : 0;
    }

    /**
     * Basis points as a percentage for display ("30", "12.5").
     *
     * @param int $bps basis points
     *
     * @return string
     */
    public static function pct($bps)
    {
        return rtrim(rtrim(number_format((int) $bps / 100, 2, '.', ''), '0'), '.');
    }

    /**
     * Checks the shares typed for an event.
     *
     * Input: array( 'organizer_name' => string, 'organizer_wallet' => string, 'partners' => array of array( name, wallet, share ) ).
     * Empty partner rows are ignored. The organizer receives what the partners leave (100% minus their shares); an empty organizer
     * wallet means the main wallet of the store.
     *
     * @param array $raw typed values (already unslashed and sanitized as text)
     *
     * @return array array( 'config' => array|null, 'errors' => array of array( 'row' => int, 'code' => string ) ). Row 0 = organizer.
     */
    public static function normalize(array $raw)
    {
        $errors = [];
        $org_raw = isset($raw['organizer_wallet']) ? trim((string) $raw['organizer_wallet']) : '';
        $org = '' === $org_raw ? '' : BlokbayTicketsWallet::normalize($org_raw);
        $partners = [];
        $seen = [];
        $sum = 0;
        if ('' !== $org_raw && '' === $org) {
            $errors[] = [
                'row' => 0,
                'code' => 'wallet_' . BlokbayTicketsWallet::problem($org_raw),
            ];
        }
        if ('' !== $org) {
            $seen[strtolower($org)] = true;
        }
        $rows = isset($raw['partners']) && is_array($raw['partners']) ? array_values($raw['partners']) : [];
        foreach ($rows as $i => $p) {
            $row = $i + 1;
            $name = self::clean_name(isset($p['name']) ? $p['name'] : '');
            $wraw = isset($p['wallet']) ? trim((string) $p['wallet']) : '';
            $share = isset($p['share']) ? trim((string) $p['share']) : '';
            if ('' === $name && '' === $wraw && '' === $share) {
                continue;
            }
            if (count($partners) >= self::MAX_PARTNERS) {
                $errors[] = [
                    'row' => $row,
                    'code' => 'too_many',
                ];
                break;
            }
            $w = BlokbayTicketsWallet::normalize($wraw);
            if ('' === $w) {
                $errors[] = [
                    'row' => $row,
                    'code' => 'wallet_' . BlokbayTicketsWallet::problem($wraw),
                ];
                continue;
            }
            if (isset($seen[strtolower($w)])) {
                $errors[] = [
                    'row' => $row,
                    'code' => 'duplicate',
                ];
                continue;
            }
            $bps = self::bps($share);
            if (!$bps || $bps >= 10000) {
                $errors[] = [
                    'row' => $row,
                    'code' => 'share',
                ];
                continue;
            }
            $seen[strtolower($w)] = true;
            $sum += $bps;
            $partners[] = [
                'name' => $name,
                'wallet' => $w,
                'bps' => $bps,
            ];
        }
        if ($sum > 10000) {
            $errors[] = [
                'row' => 0,
                'code' => 'sum',
            ];
        }
        if ($errors) {
            return [
                'config' => null,
                'errors' => $errors,
            ];
        }

        return [
            'config' => [
                'organizer_name' => self::clean_name(isset($raw['organizer_name']) ? $raw['organizer_name'] : ''),
                'organizer_wallet' => $org,
                'partners' => $partners,
            ],
            'errors' => [],
        ];
    }

    /**
     * Name of a recipient as plain text, at most 80 characters.
     *
     * @param mixed $value name
     *
     * @return string
     */
    public static function clean_name($value)
    {
        $s = is_scalar($value) ? trim(preg_replace('/[\x00-\x1F\x7F<>]/u', '', preg_replace('/<[^>]*>/', '', (string) $value))) : '';

        return function_exists('mb_substr') ? mb_substr($s, 0, 80) : substr($s, 0, 80);
    }

    /**
     * True when a saved configuration sends at least one part to a partner (otherwise everything goes to one wallet).
     *
     * @param mixed $config saved configuration
     *
     * @return bool
     */
    public static function has_partners($config)
    {
        return is_array($config) && !empty($config['partners']);
    }

    /**
     * Recipients of an event as shares that add up to 10000 basis points: the organizer (or the main wallet) receives the rest.
     *
     * @param array $config saved configuration (normalize())
     * @param string $main_wallet main wallet of the store (EIP-55) or ''
     * @param string $main_name name shown for the main wallet
     *
     * @return array list of array( 'wallet', 'name', 'bps', 'organizer' => bool )
     */
    public static function event_recipients(array $config, $main_wallet, $main_name = '')
    {
        $out = [];
        $sum = 0;
        $org = isset($config['organizer_wallet']) ? (string) $config['organizer_wallet'] : '';
        $name = isset($config['organizer_name']) && '' !== $config['organizer_name'] ? (string) $config['organizer_name'] : (string) $main_name;
        foreach (isset($config['partners']) && is_array($config['partners']) ? $config['partners'] : [] as $p) {
            $sum += (int) $p['bps'];
            $out[] = [
                'wallet' => (string) $p['wallet'],
                'name' => (string) $p['name'],
                'bps' => (int) $p['bps'],
                'organizer' => false,
            ];
        }
        if ($sum < 10000) {
            array_unshift(
                $out,
                [
                    'wallet' => '' !== $org ? $org : (string) $main_wallet,
                    'name' => $name,
                    'bps' => 10000 - $sum,
                    'organizer' => true,
                ]
            );
        }

        return $out;
    }

    /**
     * Splits an amount by shares with the largest remainder method: the parts add up exactly to the amount.
     *
     * @param int $amount amount in minor units (can be 0)
     * @param int[] $bps shares in basis points (sum 10000)
     *
     * @return int[]
     */
    public static function allocate($amount, array $bps)
    {
        $amount = (int) $amount;
        $parts = [];
        $rem = [];
        $given = 0;
        foreach (array_values($bps) as $i => $b) {
            $exact = $amount * (int) $b;
            $parts[$i] = intdiv($exact, 10000);
            $rem[$i] = $exact - $parts[$i] * 10000;
            $given += $parts[$i];
        }
        $left = $amount - $given;
        arsort($rem);
        foreach (array_keys($rem) as $i) {
            if ($left <= 0) {
                break;
            }
            ++$parts[$i];
            --$left;
        }

        return $parts;
    }

    /**
     * Blokbay fee of a payment: floor(total * 101 / 10101), 1.00% of the price paid (same formula as the service).
     *
     * @param int $total total in minor units
     *
     * @return int
     */
    public static function fee($total)
    {
        return intdiv((int) $total * self::FEE_BPS, 10000 + self::FEE_BPS);
    }

    /**
     * Plan of an order.
     *
     * Input:
     * - total:       order total in minor units;
     * - currency:    ISO code;
     * - main_wallet: main wallet of the store (EIP-55) or '';
     * - main_name:   name shown for the main wallet;
     * - lines:       list of array( 'event' => key, 'event_name' => string, 'ticket' => bool, 'qty' => int, 'gross' => minor units
     *                of the line with tax, 'config' => saved configuration or null ). Everything that is not in a line (shipping, fees) goes to the main wallet.
     *
     * Each wallet receives its gross part minus the same 1% (the fee is shared in proportion). The wallet with the largest part is the
     * principal and receives the rest, so rounding never makes a part negative.
     *
     * @param array $in input
     *
     * @return array array( 'mode' => 'single'|'split'|'manual', 'error' => string, 'recipients' => list, 'fee' => int, 'events' => map ).
     *               single: everything for the main wallet (a normal payment, no split needed);
     *               split:  the payment can be split automatically (recipients with 'rest' for the principal and 'net' for the others);
     *               manual: the order has partners but cannot be split automatically (error says why), 'net' says what each one is owed.
     */
    public static function plan(array $in)
    {
        $total = (int) $in['total'];
        $currency = strtoupper((string) $in['currency']);
        $main = isset($in['main_wallet']) ? (string) $in['main_wallet'] : '';
        $mname = isset($in['main_name']) ? (string) $in['main_name'] : '';
        $gross = []; // lowercase wallet => array( wallet, name, gross ).
        $events = [];
        $any = false;
        $sum = 0;
        $add = function ($wallet, $name, $amount) use (&$gross) {
            $k = strtolower($wallet);
            if (!isset($gross[$k])) {
                $gross[$k] = [
                    'wallet' => $wallet,
                    'name' => $name,
                    'gross' => 0,
                ];
            } elseif ('' === $gross[$k]['name'] && '' !== $name) {
                $gross[$k]['name'] = $name;
            }
            $gross[$k]['gross'] += $amount;
        };
        foreach (isset($in['lines']) && is_array($in['lines']) ? $in['lines'] : [] as $l) {
            $amount = max(0, (int) $l['gross']);
            $sum += $amount;
            $cfg = isset($l['config']) && is_array($l['config']) ? $l['config'] : [];
            $key = (string) $l['event'];
            if (!isset($events[$key])) {
                $events[$key] = [
                    'name' => (string) $l['event_name'],
                    'qty' => 0,
                    'gross' => 0,
                    'ticket' => false,
                    'parts' => [],
                ];
            }
            $events[$key]['ticket'] = $events[$key]['ticket'] || !empty($l['ticket']);
            $events[$key]['qty'] += max(0, (int) $l['qty']);
            $events[$key]['gross'] += $amount;
            $recipients = self::event_recipients($cfg, '' !== $main ? $main : self::MAIN, $mname);
            if (self::has_partners($cfg) || (isset($cfg['organizer_wallet']) && '' !== $cfg['organizer_wallet'] && !self::same($cfg['organizer_wallet'], $main))) {
                $any = true;
            }
            foreach (self::allocate($amount, array_column($recipients, 'bps')) as $i => $part) {
                $add($recipients[$i]['wallet'], $recipients[$i]['name'], $part);
                $wk = strtolower($recipients[$i]['wallet']);
                $events[$key]['parts'][$wk] = (isset($events[$key]['parts'][$wk]) ? $events[$key]['parts'][$wk] : 0) + $part;
                $events[$key]['names'][$wk] = $recipients[$i]['name'];
                $events[$key]['wallets'][$wk] = $recipients[$i]['wallet'];
            }
        }
        if (!$any) {
            return [
                'mode' => 'single',
                'error' => '',
                'recipients' => [],
                'fee' => self::fee($total),
                'events' => self::net_events($events, $total),
            ];
        }
        $extra = $total - $sum; // Shipping, fees and rounding of the store: main wallet.
        if (0 !== $extra) {
            $add('' !== $main ? $main : self::MAIN, $mname, $extra);
        }
        if ('' === $main && isset($gross[strtolower(self::MAIN)]) && 0 !== $gross[strtolower(self::MAIN)]['gross']) {
            // Part of the order belongs to the main wallet of the store, which is not set.
            return self::manual('main_wallet', $gross, $events, $total);
        }
        foreach ($gross as $k => $g) {
            if ($g['gross'] < 0) {
                return self::manual('total', $gross, $events, $total);
            }
            if (0 === $g['gross']) {
                unset($gross[$k]);
            }
        }
        if (count($gross) < 2) {
            // One wallet only: if it is the main wallet this is a normal payment, otherwise the split needs a second wallet.
            $only = reset($gross);
            if ($only && self::same($only['wallet'], $main)) {
                return [
                    'mode' => 'single',
                    'error' => '',
                    'recipients' => [],
                    'fee' => self::fee($total),
                    'events' => self::net_events($events, $total),
                ];
            }

            return self::manual('one_wallet', $gross, $events, $total);
        }
        if (count($gross) > self::MAX_RECIPIENTS) {
            return self::manual('too_many', $gross, $events, $total);
        }
        if ($total < (isset(self::MIN_TOTAL[$currency]) ? self::MIN_TOTAL[$currency] : 1000)) {
            return self::manual('amount', $gross, $events, $total);
        }
        $recipients = self::net($gross, $total, $main);
        $min = isset(self::MIN_PART[$currency]) ? self::MIN_PART[$currency] : 100;
        foreach ($recipients as $r) {
            if ($r['net'] < $min) {
                return self::manual('min', $gross, $events, $total);
            }
        }

        return [
            'mode' => 'split',
            'error' => '',
            'recipients' => $recipients,
            'fee' => self::fee($total),
            'events' => self::net_events($events, $total),
        ];
    }

    /**
     * Net parts: each wallet receives floor(gross * (total - fee) / total); the principal (largest gross part, the main wallet on a
     * tie) receives the rest. The principal is listed first.
     *
     * @param array $gross wallets with gross parts
     * @param int $total total
     * @param string $main main wallet
     *
     * @return array
     */
    private static function net(array $gross, $total, $main)
    {
        $fee = self::fee($total);
        $net = $total - $fee;
        $pkey = null;
        $pbest = -1;
        foreach ($gross as $k => $g) {
            if ($g['gross'] > $pbest || ($g['gross'] === $pbest && self::same($g['wallet'], $main))) {
                $pkey = $k;
                $pbest = $g['gross'];
            }
        }
        $out = [];
        $given = 0;
        foreach ($gross as $k => $g) {
            if ($k === $pkey) {
                continue;
            }
            $part = $total > 0 ? intdiv($g['gross'] * $net, $total) : 0;
            $given += $part;
            $out[] = [
                'wallet' => $g['wallet'],
                'name' => $g['name'],
                'rest' => false,
                'gross' => $g['gross'],
                'net' => $part,
            ];
        }
        array_unshift(
            $out,
            [
                'wallet' => $gross[$pkey]['wallet'],
                'name' => $gross[$pkey]['name'],
                'rest' => true,
                'gross' => $gross[$pkey]['gross'],
                'net' => $net - $given,
            ]
        );

        return $out;
    }

    /**
     * Plan that cannot be split automatically: what each wallet is owed, for an order note.
     *
     * @param string $error reason
     * @param array $gross wallets with gross parts
     * @param array $events events
     * @param int $total total
     *
     * @return array
     */
    private static function manual($error, array $gross, array $events, $total)
    {
        $fee = self::fee($total);
        $out = [];
        foreach ($gross as $g) {
            if ($g['gross'] > 0) {
                $out[] = [
                    'wallet' => $g['wallet'],
                    'name' => $g['name'],
                    'rest' => false,
                    'gross' => $g['gross'],
                    'net' => $total > 0 ? intdiv($g['gross'] * ($total - $fee), $total) : 0,
                ];
            }
        }

        return [
            'mode' => 'manual',
            'error' => $error,
            'recipients' => $out,
            'fee' => $fee,
            'events' => self::net_events($events, $total),
        ];
    }

    /**
     * Events with the net part of each wallet (gross part minus the shared 1%).
     *
     * @param array $events events with gross parts
     * @param int $total order total
     *
     * @return array
     */
    private static function net_events(array $events, $total)
    {
        $ratio_num = $total - self::fee($total);
        foreach ($events as $k => $e) {
            $parts = [];
            foreach ($e['parts'] as $wk => $g) {
                $parts[] = [
                    'wallet' => isset($e['wallets'][$wk]) ? $e['wallets'][$wk] : $wk,
                    'name' => isset($e['names'][$wk]) ? $e['names'][$wk] : '',
                    'gross' => $g,
                    'net' => $total > 0 ? intdiv($g * $ratio_num, $total) : 0,
                ];
            }
            $events[$k] = [
                'name' => $e['name'],
                'qty' => $e['qty'],
                'gross' => $e['gross'],
                'ticket' => $e['ticket'],
                'parts' => $parts,
            ];
        }

        return $events;
    }

    /**
     * Same wallet, whatever the letter case.
     *
     * @param string $a first
     * @param string $b second
     *
     * @return bool
     */
    public static function same($a, $b)
    {
        return '' !== (string) $a && strtolower((string) $a) === strtolower((string) $b);
    }

    /**
     * Minor units as a decimal string ("1250" with 2 decimals = "12.50").
     *
     * @param int $minor amount in minor units
     * @param int $decimals decimals
     *
     * @return string
     */
    public static function minor_str($minor, $decimals)
    {
        $minor = (int) $minor;
        if (0 === (int) $decimals) {
            return (string) $minor;
        }
        $neg = $minor < 0;
        $s = str_pad((string) abs($minor), $decimals + 1, '0', STR_PAD_LEFT);

        return ($neg ? '-' : '') . substr($s, 0, -$decimals) . '.' . substr($s, -$decimals);
    }

    /**
     * Decimal amount in minor units (rounded to the decimals of the currency).
     *
     * @param float|string $value amount
     * @param int $decimals decimals
     *
     * @return int
     */
    public static function to_minor($value, $decimals)
    {
        return (int) round((float) $value * pow(10, (int) $decimals));
    }
}
