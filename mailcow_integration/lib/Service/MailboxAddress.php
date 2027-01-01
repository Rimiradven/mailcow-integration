<?php
declare(strict_types=1);

namespace OCA\MailcowIntegration\Service;

final class MailboxAddress {
    public static function forUid(string $uid, string $domain): ?string {
        $local = strtolower($uid);
        $suffix = '@' . $domain;
        if (str_ends_with($local, $suffix)) {
            $local = substr($local, 0, -strlen($suffix));
        }
        $address = $local . $suffix;
        return strlen($local) <= 64 && strlen($address) <= 254
            && preg_match('/\A[a-z0-9_-]+(?:\.[a-z0-9_-]+)*\z/', $local) === 1 ? $address : null;
    }
}
