<?php
namespace IcctChat;

/** A small, versioned, authenticated datagram. Never deserialize PHP objects. */
final class Protocol
{
    public const MAX_PACKET = 1200;
    public const MAX_TRANSFER = 12 * 1024 * 1024;
    public const MAX_FILE = 8 * 1024 * 1024;
    public const CHUNK_SIZE = 512;

    public static function id(): string { return bin2hex(random_bytes(16)); }
    public static function validId($id): bool { return is_string($id) && preg_match('/^[a-f0-9]{32}$/D', $id); }

    public static function encode(string $from, string $to, string $key, array $payload): string
    {
        if (!self::validId($from) || !self::validId($to) || strlen($key) !== 32) {
            throw new \InvalidArgumentException('Invalid peer identity or key.');
        }
        $header = 'ICC1' . hex2bin($from) . hex2bin($to);
        $nonce = random_bytes(12);
        $plain = json_encode(['time' => time(), 'data' => $payload], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $header, 16);
        if ($cipher === false) throw new \RuntimeException('Encryption failed.');
        $packet = $header . $nonce . $tag . $cipher;
        if (strlen($packet) > self::MAX_PACKET) throw new \InvalidArgumentException('Message is too large.');
        return $packet;
    }

    public static function sender(string $packet): string
    {
        if (strlen($packet) < 65 || strlen($packet) > self::MAX_PACKET || substr($packet, 0, 4) !== 'ICC1') {
            throw new \InvalidArgumentException('Invalid packet.');
        }
        return bin2hex(substr($packet, 4, 16));
    }

    public static function decode(string $packet, string $node, string $key): array
    {
        self::sender($packet);
        if (strlen($key) !== 32 || !hash_equals($node, bin2hex(substr($packet, 20, 16)))) {
            throw new \InvalidArgumentException('Wrong recipient.');
        }
        $plain = openssl_decrypt(substr($packet, 64), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            substr($packet, 36, 12), substr($packet, 48, 16), substr($packet, 0, 36));
        if ($plain === false) throw new \InvalidArgumentException('Unauthenticated packet.');
        $value = json_decode($plain, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($value) || !is_int($value['time'] ?? null) || abs(time() - $value['time']) > 300 || !is_array($value['data'] ?? null)) {
            throw new \InvalidArgumentException('Expired or invalid packet.');
        }
        return $value['data'];
    }

    public static function text($text): string
    {
        if (!is_string($text) || !preg_match('//u', $text) || trim($text) === '' || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $text)) {
            throw new \InvalidArgumentException('Enter a valid text message.');
        }
        return $text;
    }

    public static function username($name): bool
    {
        return is_string($name) && $name !== '' && strlen($name) <= 200 && preg_match('//u', $name) &&
            preg_match_all('/./us', $name) <= 50;
    }
}
