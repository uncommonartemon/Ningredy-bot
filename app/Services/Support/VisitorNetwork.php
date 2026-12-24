<?php

namespace App\Services\Support;

use Illuminate\Http\Request;

/**
 * By what a limit counts a visitor. An IPv4 address is one line, one home or one office. With IPv6 a single line is given
 * a whole /64, and its owner may send every request from another address of it: counted by the address, no limit holds.
 */
final class VisitorNetwork
{
    public static function of(Request $request): string
    {
        return self::ofAddress((string) $request->ip());
    }

    /** IPv4 as it is, also when it comes written as IPv6; IPv6 by its /64. */
    public static function ofAddress(string $address): string
    {
        $bytes = @inet_pton($address);
        if ($bytes === false || strlen($bytes) !== 16) {
            return $address;
        }

        return str_starts_with($bytes, str_repeat("\0", 10)."\xFF\xFF")
            ? (string) inet_ntop(substr($bytes, 12))
            : inet_ntop(substr($bytes, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
