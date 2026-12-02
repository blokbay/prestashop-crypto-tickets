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
 * Wallet helpers.
 */
class BlokbayTicketsWallet
{
    /**
     * Round constants of Keccak-f[1600], as [high 32 bits, low 32 bits].
     *
     * @var array
     */
    private static $rc = [
        [0x00000000, 0x00000001], [0x00000000, 0x00008082], [0x80000000, 0x0000808A], [0x80000000, 0x80008000],
        [0x00000000, 0x0000808B], [0x00000000, 0x80000001], [0x80000000, 0x80008081], [0x80000000, 0x00008009],
        [0x00000000, 0x0000008A], [0x00000000, 0x00000088], [0x00000000, 0x80008009], [0x00000000, 0x8000000A],
        [0x00000000, 0x8000808B], [0x80000000, 0x0000008B], [0x80000000, 0x00008089], [0x80000000, 0x00008003],
        [0x80000000, 0x00008002], [0x80000000, 0x00000080], [0x00000000, 0x0000800A], [0x80000000, 0x8000000A],
        [0x80000000, 0x80008081], [0x80000000, 0x00008080], [0x00000000, 0x80000001], [0x80000000, 0x80008008],
    ];

    /**
     * Rotation offsets, indexed by x + 5 * y.
     *
     * @var int[]
     */
    private static $rot = [0, 1, 62, 28, 27, 36, 44, 6, 55, 20, 3, 10, 43, 25, 39, 41, 45, 15, 21, 8, 18, 2, 61, 56, 14];

    /**
     * Checks an EVM address and returns it in EIP-55 form, or an empty string when it is not valid.
     * All lowercase or all uppercase addresses are accepted (no checksum to check); mixed case must match the checksum.
     * The zero address is refused.
     *
     * @param mixed $value address typed by a person
     *
     * @return string
     */
    public static function normalize($value)
    {
        $s = is_scalar($value) ? trim((string) $value) : '';
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $s)) {
            return '';
        }
        $hex = substr($s, 2);
        if ('' === ltrim($hex, '0')) {
            return '';
        }
        $sum = self::checksum($s);
        $mixed = preg_match('/[a-f]/', $hex) && preg_match('/[A-F]/', $hex);
        if ($mixed && $sum !== $s) {
            return '';
        }

        return $sum;
    }

    /**
     * Why an address is not accepted: '' when valid, 'empty', 'format', 'checksum' or 'zero'.
     *
     * @param mixed $value address typed by a person
     *
     * @return string
     */
    public static function problem($value)
    {
        $s = is_scalar($value) ? trim((string) $value) : '';
        if ('' === $s) {
            return 'empty';
        }
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $s)) {
            return 'format';
        }
        if ('' === ltrim(substr($s, 2), '0')) {
            return 'zero';
        }

        return '' === self::normalize($s) ? 'checksum' : '';
    }

    /**
     * EIP-55 form of a valid address.
     *
     * @param string $address 0x followed by 40 hex characters
     *
     * @return string
     */
    public static function checksum($address)
    {
        $low = strtolower(substr((string) $address, 2));
        $hash = self::keccak256($low);
        $out = '0x';
        for ($i = 0; $i < 40; ++$i) {
            $c = $low[$i];
            $out .= (ctype_alpha($c) && hexdec($hash[$i]) >= 8) ? strtoupper($c) : $c;
        }

        return $out;
    }

    /**
     * Same wallet, whatever the letter case.
     *
     * @param string $a first address
     * @param string $b second address
     *
     * @return bool
     */
    public static function same($a, $b)
    {
        return '' !== (string) $a && strtolower((string) $a) === strtolower((string) $b);
    }

    /**
     * Keccak-256 (the hash used by Ethereum, padding 0x01, not SHA3-256) of a byte string, as 64 hex characters.
     * Lanes are kept as two 32-bit halves so that the code works the same on every PHP build.
     *
     * @param string $data bytes
     *
     * @return string
     */
    public static function keccak256($data)
    {
        $rate = 136;
        $data = (string) $data;
        $pad = $rate - (strlen($data) % $rate);
        $data .= (1 === $pad) ? chr(0x81) : chr(0x01) . str_repeat(chr(0), $pad - 2) . chr(0x80);
        $st = array_fill(0, 25, [0, 0]);
        foreach (str_split($data, $rate) as $block) {
            for ($i = 0; $i < 17; ++$i) {
                $w = unpack('V2', substr($block, $i * 8, 8));
                $st[$i][1] ^= $w[1];
                $st[$i][0] ^= $w[2];
            }
            $st = self::permute($st);
        }
        $out = '';
        for ($i = 0; $i < 4; ++$i) {
            $out .= pack('V2', $st[$i][1], $st[$i][0]);
        }

        return bin2hex($out);
    }

    /**
     * Rotates a 64-bit lane left.
     *
     * @param array $l lane [hi, lo]
     * @param int $n bits
     *
     * @return array
     */
    private static function rotl($l, $n)
    {
        $hi = $l[0];
        $lo = $l[1];
        if ($n >= 32) {
            list($hi, $lo) = [$lo, $hi];
            $n -= 32;
        }
        if (0 === $n) {
            return [$hi, $lo];
        }

        return [
            (($hi << $n) | ($lo >> (32 - $n))) & 0xFFFFFFFF,
            (($lo << $n) | ($hi >> (32 - $n))) & 0xFFFFFFFF,
        ];
    }

    /**
     * Keccak-f[1600] permutation.
     *
     * @param array $a state: 25 lanes [hi, lo]
     *
     * @return array
     */
    private static function permute($a)
    {
        for ($round = 0; $round < 24; ++$round) {
            $c = [];
            for ($x = 0; $x < 5; ++$x) {
                $c[$x] = [
                    $a[$x][0] ^ $a[$x + 5][0] ^ $a[$x + 10][0] ^ $a[$x + 15][0] ^ $a[$x + 20][0],
                    $a[$x][1] ^ $a[$x + 5][1] ^ $a[$x + 10][1] ^ $a[$x + 15][1] ^ $a[$x + 20][1],
                ];
            }
            for ($x = 0; $x < 5; ++$x) {
                $r = self::rotl($c[($x + 1) % 5], 1);
                $d = [$c[($x + 4) % 5][0] ^ $r[0], $c[($x + 4) % 5][1] ^ $r[1]];
                for ($y = 0; $y < 25; $y += 5) {
                    $a[$x + $y][0] ^= $d[0];
                    $a[$x + $y][1] ^= $d[1];
                }
            }
            $b = [];
            for ($x = 0; $x < 5; ++$x) {
                for ($y = 0; $y < 5; ++$y) {
                    $b[$y + 5 * ((2 * $x + 3 * $y) % 5)] = self::rotl($a[$x + 5 * $y], self::$rot[$x + 5 * $y]);
                }
            }
            for ($x = 0; $x < 5; ++$x) {
                for ($y = 0; $y < 25; $y += 5) {
                    $n1 = $b[(($x + 1) % 5) + $y];
                    $n2 = $b[(($x + 2) % 5) + $y];
                    $a[$x + $y] = [
                        ($b[$x + $y][0] ^ ((~$n1[0]) & $n2[0])) & 0xFFFFFFFF,
                        ($b[$x + $y][1] ^ ((~$n1[1]) & $n2[1])) & 0xFFFFFFFF,
                    ];
                }
            }
            $a[0][0] ^= self::$rc[$round][0];
            $a[0][1] ^= self::$rc[$round][1];
        }

        return $a;
    }
}
