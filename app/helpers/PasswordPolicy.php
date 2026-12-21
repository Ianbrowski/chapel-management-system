<?php

/**
 * PasswordPolicy — Centralized password strength validation helper.
 * Ensures consistent server-side enforcement across registration, profile updates,
 * password resets, and initial temporary user provisioning.
 */
class PasswordPolicy
{
    public const MIN_LENGTH = 8;
    public const MAX_BYTES  = 72; // bcrypt hard ceiling

    private const WEAK_PASSWORDS = [
        'password', 'password1', 'password123', '12345678', '123456789', '1234567890',
        'qwerty12', 'qwerty123', 'admin123', 'welcome1', 'welcome123', 'letmein1',
        'cathedral1', 'parish123', 'member123', 'changeme1',
    ];

    /**
     * Validate a raw (untrimmed) password string.
     *
     * @return string|null Human-readable error message if invalid, or null if valid.
     */
    public static function validate(string $password, string $username = '', int $minLength = self::MIN_LENGTH): ?string
    {
        if (trim($password) === '') {
            return 'Password cannot be blank or spaces only.';
        }

        $byteLen = strlen($password);
        $charLen = function_exists('mb_strlen') ? mb_strlen($password, 'UTF-8') : $byteLen;

        if ($charLen < $minLength) {
            return "Password must be at least {$minLength} characters long.";
        }
        if ($byteLen > self::MAX_BYTES) {
            return 'Password cannot exceed ' . self::MAX_BYTES . ' characters.';
        }

        if (!preg_match('/[a-zA-Z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Password must include both letters and numbers.';
        }

        $cleanUsername = trim($username);
        if ($cleanUsername !== '' && strlen($cleanUsername) >= 3 && stripos($password, $cleanUsername) !== false) {
            return 'Password cannot contain your username.';
        }

        if (in_array(strtolower(trim($password)), self::WEAK_PASSWORDS, true)) {
            return 'That password is too common. Please choose a stronger password.';
        }

        return null;
    }
}
