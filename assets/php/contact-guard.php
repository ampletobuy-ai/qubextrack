<?php
/**
 * Spam protection for the contact form: visitor address, form pass, hourly and daily limits, repeated messages.
 * Used by contact.php and contact-public.php. Records are kept in one file, with no names, emails or messages in it.
 */

const GUARD_START = "<?php exit; ?>\n"; // the file is .php so that nobody can read it in a browser
const GUARD_MAX_AGE = 86400;            // a form pass works for one day

/** The first folder PHP can write to: storage/rate-limit, or else the server's temporary folder. */
function guardFile(): string
{
    static $file = null;
    if ($file !== null) {
        return $file;
    }
    $own = __DIR__ . '/storage/rate-limit';
    if (!is_dir($own)) {
        @mkdir($own, 0775, true);
    }
    $temp = rtrim(sys_get_temp_dir(), '/') . '/qubextrack-form-' . substr(hash('sha256', __DIR__), 0, 12);
    if (!is_dir($own) || !is_writable($own)) {
        if (!is_dir($temp)) {
            @mkdir($temp, 0700, true);
        }
        if (is_dir($temp) && is_writable($temp)) {
            return $file = $temp . '/guard.php';
        }
    }
    return $file = $own . '/guard.php';
}

/**
 * Open the records, let $work change them, and save. Only one request at a time can do this.
 *
 * @throws RuntimeException when the file cannot be written
 */
function guardWith(callable $work)
{
    $handle = @fopen(guardFile(), 'c+');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        error_log('Contact form: cannot write ' . guardFile());
        throw new RuntimeException('guard storage');
    }
    try {
        $text = (string) stream_get_contents($handle);
        $state = json_decode(substr($text, strlen(GUARD_START)), true);
        if (!is_array($state) || empty($state['secret'])) {
            $state = ['secret' => bin2hex(random_bytes(32))];
        }
        $state += ['sent' => []];
        // forget everything older than two days
        $state['sent'] = array_values(array_filter($state['sent'], static function ($s) {
            return $s['time'] > time() - 172800;
        }));
        $result = $work($state);
        $new = GUARD_START . json_encode($state);
        if ($new !== $text) {
            rewind($handle);
            if (fwrite($handle, $new) !== strlen($new) || !ftruncate($handle, strlen($new)) || !fflush($handle)) {
                error_log('Contact form: cannot save ' . guardFile());
                throw new RuntimeException('guard storage');
            }
        }
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/** A signed pass that says when the form was opened. The browser cannot make or change one. */
function guardNewPass(): string
{
    $secret = guardWith(static function (array &$state) {
        return $state['secret'];
    });
    $body = time() . '.' . bin2hex(random_bytes(12));
    return $body . '.' . hash_hmac('sha256', $body, $secret);
}

/** Seconds since the form was opened, or null when the pass is missing, changed or too old. */
function guardPassAge(string $pass, string $secret): ?int
{
    $parts = explode('.', $pass);
    if (count($parts) !== 3 || !ctype_digit($parts[0])) {
        return null;
    }
    if (!hash_equals(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $secret), $parts[2])) {
        return null;
    }
    $age = time() - (int) $parts[0];
    return $age < 0 || $age > GUARD_MAX_AGE ? null : $age;
}

/**
 * Check a message and hold a place for it, before the email goes out.
 *
 * @return array{0: string, 1: string} result (ok, expired, early, hour, day, repeat) and the place's id
 */
function guardReserve(string $pass, string $ip, string $email, string $message, int $minSeconds, int $perHour, int $perDay): array
{
    return guardWith(static function (array &$state) use ($pass, $ip, $email, $message, $minSeconds, $perHour, $perDay) {
        $secret = $state['secret'];
        $mark = static function (string $text) use ($secret): string {
            return substr(hash_hmac('sha256', $text, $secret), 0, 32);
        };
        $age = guardPassAge($pass, $secret);
        $passMark = $mark('pass ' . $pass);
        if ($age === null || in_array($passMark, array_column($state['sent'], 'pass'), true)) {
            return ['expired', ''];
        }
        if ($age < $minSeconds) {
            return ['early', ''];
        }

        $text = function_exists('mb_strtolower') ? mb_strtolower($message, 'UTF-8') : strtolower($message);
        $text = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text);
        $same = [$mark('mail ' . strtolower($email) . ' ' . $text)];
        if (strlen($text) >= 80) {
            $same[] = $mark('text ' . $text); // a long message, sent again from another email address
        }
        $ipMark = $mark('ip ' . guardIpGroup($ip));
        $today = guardDay(time());
        $hour = $day = 0;
        foreach ($state['sent'] as $s) {
            if ($s['time'] > time() - 86400 && array_intersect($same, $s['same'])) {
                return ['repeat', ''];
            }
            $hour += $s['ip'] === $ipMark && $s['time'] > time() - 3600 ? 1 : 0;
            $day += guardDay($s['time']) === $today ? 1 : 0;
        }
        // when the server cannot see the visitor's own address, everyone would share one hourly limit
        if ($perHour > 0 && $hour >= $perHour && guardIsPublicIp($ip)) {
            return ['hour', ''];
        }
        if ($perDay > 0 && $day >= $perDay) {
            return ['day', ''];
        }
        $state['sent'][] = ['time' => time(), 'ip' => $ipMark, 'pass' => $passMark, 'same' => $same];
        return ['ok', $passMark];
    });
}

/** Give the place back when the email could not be sent, so the visitor can try again. */
function guardRelease(string $id): void
{
    guardWith(static function (array &$state) use ($id) {
        $state['sent'] = array_values(array_filter($state['sent'], static function ($s) use ($id) {
            return $s['pass'] !== $id;
        }));
    });
}

/** The date in India, for the daily limit. */
function guardDay(int $time): string
{
    return gmdate('Y-m-d', $time + 19800);
}

/** One home or office usually has a whole /64 of IPv6 addresses, so count them as one. */
function guardIpGroup(string $ip): string
{
    $raw = @inet_pton($ip);
    return $raw !== false && strlen($raw) === 16 ? bin2hex(substr($raw, 0, 8)) : $ip;
}

function guardIsPublicIp(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

function guardInRange(string $ip, string $range): bool
{
    [$net, $bits] = explode('/', $range);
    $a = @inet_pton($ip);
    $b = @inet_pton($net);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) {
        return false;
    }
    $bytes = intdiv((int) $bits, 8);
    $left = (int) $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
        return false;
    }
    $mask = (0xff << (8 - $left)) & 0xff;
    return $left === 0 || (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
}

/**
 * The visitor's address. Headers can be written by anyone, so they are used only when our own proxy
 * (Traefik and nginx, on a private address) or Cloudflare passed the request on.
 */
function guardClientIp(array $server): string
{
    // https://www.cloudflare.com/ips/
    $cloudflare = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
        '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];
    $ip = (string) ($server['REMOTE_ADDR'] ?? '');
    if (!guardIsPublicIp($ip)) {
        // read from the end: the last public address was added by our own proxy, earlier ones may be invented
        foreach (array_reverse(explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))) as $hop) {
            if (guardIsPublicIp(trim($hop))) {
                $ip = trim($hop);
                break;
            }
        }
    }
    $visitor = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
    if (filter_var($visitor, FILTER_VALIDATE_IP)) {
        foreach ($cloudflare as $range) {
            if (guardInRange($ip, $range)) {
                return $visitor;
            }
        }
    }
    return $ip !== '' ? $ip : '0.0.0.0';
}
