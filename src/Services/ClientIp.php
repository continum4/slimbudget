<?php
declare(strict_types=1);

namespace App\Services;

use Psr\Http\Message\ServerRequestInterface as Request;

/** Address of the visitor. X-Forwarded-For only counts when it comes from a proxy listed in the settings. */
final class ClientIp
{
    /** @param string[] $trusted addresses or ranges such as 10.0.0.0/8 or 2001:db8::/32 */
    public function __construct(private array $trusted)
    {
    }

    public function of(Request $request): string
    {
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $hops = array_reverse(array_map('trim', explode(',', $request->getHeaderLine('X-Forwarded-For'))));
        foreach ($hops as $hop) {
            // The nearest hop that is not ours is the client: anything before it can be forged
            if (!$this->trusts($ip) || !filter_var($hop, FILTER_VALIDATE_IP)) {
                break;
            }
            $ip = $hop;
        }
        return $ip;
    }

    private function trusts(string $ip): bool
    {
        $address = @inet_pton($ip);
        if ($address === false) {
            return false;
        }
        foreach ($this->trusted as $entry) {
            [$network, $bits] = explode('/', (string) $entry, 2) + [1 => null];
            $range = @inet_pton($network);
            if ($range === false || strlen($range) !== strlen($address)) {
                continue;
            }
            $max = strlen($range) * 8;
            $bits = $bits === null ? $max : filter_var($bits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
            if ($bits !== false && self::prefix($address, $bits) === self::prefix($range, $bits)) {
                return true;
            }
        }
        return false;
    }

    /** First $bits bits of a binary address, the rest set to zero. */
    private static function prefix(string $binary, int $bits): string
    {
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        $prefix = substr($binary, 0, $bytes);
        if ($rest) {
            $prefix .= chr(ord($binary[$bytes]) & (0xFF << (8 - $rest)) & 0xFF);
        }
        return $prefix;
    }
}
