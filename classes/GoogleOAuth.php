<?php
declare(strict_types=1);

/**
 * GoogleOAuth - secure Google OAuth 2.0 Authorization Code Flow + OpenID Connect
 * RS256 ID token verifier using PHP 8.0+, ext-curl, and ext-openssl (zero external dependencies).
 *
 * Environment variables required:
 * - GOOGLE_CLIENT_ID
 * - GOOGLE_CLIENT_SECRET
 * - GOOGLE_REDIRECT_URI
 */
final class GoogleOAuth
{
    private const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const JWKS_ENDPOINT  = 'https://www.googleapis.com/oauth2/v3/certs';

    private const STATE_SESSION_KEY   = 'google_oauth_state';
    private const NONCE_SESSION_KEY   = 'google_oauth_nonce';
    private const EXPIRES_SESSION_KEY = 'google_oauth_expires';

    private const STATE_TTL_SECONDS = 600; // 10 minutes
    private const CLOCK_SKEW        = 60;  // 60 seconds leeway for exp/iat
    private const JWKS_CACHE_TTL    = 300; // 5 minutes transient cache in /tmp

    private function __construct()
    {
    }

    /**
     * @return array{client_id: string, client_secret: string, redirect_uri: string}
     */
    public static function config(): array
    {
        return [
            'client_id'     => trim((string) env_value('GOOGLE_CLIENT_ID', '')),
            'client_secret' => trim((string) env_value('GOOGLE_CLIENT_SECRET', '')),
            'redirect_uri'  => trim((string) env_value('GOOGLE_REDIRECT_URI', '')),
        ];
    }

    public static function isConfigured(): bool
    {
        $c = self::config();
        return $c['client_id'] !== '' && $c['client_secret'] !== '' && $c['redirect_uri'] !== '';
    }

    /**
     * Generate CSRF state & OIDC nonce, persist in session, and return Google's authorization URL.
     */
    public static function startAuthorizationUrl(): string
    {
        $c = self::config();
        if (!self::isConfigured()) {
            throw new RuntimeException('Google Sign-In is not configured.');
        }

        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));

        $_SESSION[self::STATE_SESSION_KEY] = $state;
        $_SESSION[self::NONCE_SESSION_KEY] = $nonce;
        $_SESSION[self::EXPIRES_SESSION_KEY] = time() + self::STATE_TTL_SECONDS;

        $params = [
            'client_id'     => $c['client_id'],
            'redirect_uri'  => $c['redirect_uri'],
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $state,
            'nonce'         => $nonce,
            'prompt'        => 'select_account',
            'access_type'   => 'online',
        ];

        return self::AUTH_ENDPOINT . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Validate and consume the OAuth state & nonce stored in the user's session.
     *
     * @return array{ok: bool, nonce: ?string}
     */
    public static function validateAndConsumeState(?string $returnedState): array
    {
        $expectedState = $_SESSION[self::STATE_SESSION_KEY] ?? null;
        $expectedNonce = $_SESSION[self::NONCE_SESSION_KEY] ?? null;
        $expiresAt = $_SESSION[self::EXPIRES_SESSION_KEY] ?? null;

        // Always consume state & nonce immediately to prevent replay attacks
        unset(
            $_SESSION[self::STATE_SESSION_KEY],
            $_SESSION[self::NONCE_SESSION_KEY],
            $_SESSION[self::EXPIRES_SESSION_KEY]
        );

        if (
            !is_string($returnedState) || $returnedState === ''
            || !is_string($expectedState) || $expectedState === ''
            || !is_int($expiresAt) || time() > $expiresAt
        ) {
            return ['ok' => false, 'nonce' => null];
        }

        if (!hash_equals($expectedState, $returnedState)) {
            return ['ok' => false, 'nonce' => null];
        }

        return [
            'ok'    => true,
            'nonce' => is_string($expectedNonce) && $expectedNonce !== '' ? $expectedNonce : null,
        ];
    }

    /**
     * Exchange an authorization code for Google OAuth tokens (returns the raw ID token).
     */
    public static function exchangeCodeForIdToken(string $code): string
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL extension is required for Google Sign-In.');
        }

        $c = self::config();
        if (!self::isConfigured()) {
            throw new RuntimeException('Google Sign-In is not configured.');
        }

        $postBody = http_build_query([
            'code'          => $code,
            'client_id'     => $c['client_id'],
            'client_secret' => $c['client_secret'],
            'redirect_uri'  => $c['redirect_uri'],
            'grant_type'    => 'authorization_code',
        ], '', '&', PHP_QUERY_RFC3986);

        $ch = curl_init(self::TOKEN_ENDPOINT);
        if ($ch === false) {
            throw new RuntimeException('Could not initialize token exchange request.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $postBody,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $errNo = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errNo !== 0 || !is_string($raw) || $status !== 200) {
            error_log('DocVault Google OAuth token exchange failed (HTTP ' . $status . ', curl ' . $errNo . ').');
            throw new RuntimeException('Could not complete Google authentication.');
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['id_token']) || !is_string($data['id_token'])) {
            error_log('DocVault Google OAuth token response missing id_token.');
            throw new RuntimeException('Could not complete Google authentication.');
        }

        return $data['id_token'];
    }

    /**
     * Cryptographically verify a Google OpenID Connect ID token (RS256 signature via Google JWKS,
     * issuer, audience, expiry, nonce, subject, and verified email).
     *
     * @param array<string, mixed>|null $jwksOverride Optional JWKS payload for deterministic unit testing
     * @return array{google_id: string, email: string, name: string}
     */
    public static function verifyIdToken(
        string $idToken,
        ?string $expectedNonce = null,
        ?array $jwksOverride = null,
        ?int $nowOverride = null,
        ?string $clientIdOverride = null
    ): array {
        $parts = explode('.', trim($idToken));
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid Google ID token format.');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $headerJson = self::base64UrlDecode($encodedHeader);
        $payloadJson = self::base64UrlDecode($encodedPayload);
        $signature = self::base64UrlDecode($encodedSignature);

        if ($headerJson === null || $payloadJson === null || $signature === null || $signature === '') {
            throw new RuntimeException('Invalid Google ID token encoding.');
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($payload)) {
            throw new RuntimeException('Invalid Google ID token JSON.');
        }

        // Strict algorithm check: only RS256 is accepted
        if (($header['alg'] ?? '') !== 'RS256') {
            throw new RuntimeException('Unsupported Google ID token algorithm.');
        }

        $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : '';
        if ($kid === '') {
            throw new RuntimeException('Missing key identifier in Google ID token.');
        }

        $jwks = $jwksOverride ?? self::fetchJwks();
        $jwk = self::findJwkByKid($jwks, $kid);
        if ($jwk === null && $jwksOverride === null) {
            // Key rotation fallback: refresh JWKS once bypassing cache
            $jwks = self::fetchJwks(true);
            $jwk = self::findJwkByKid($jwks, $kid);
        }
        if ($jwk === null) {
            throw new RuntimeException('Matching Google signing key not found.');
        }

        $pem = self::jwkToRsaPublicKeyPem($jwk);
        $signingInput = $encodedHeader . '.' . $encodedPayload;
        $verified = openssl_verify($signingInput, $signature, $pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            throw new RuntimeException('Google ID token signature verification failed.');
        }

        // Validate issuer
        $iss = isset($payload['iss']) && is_string($payload['iss']) ? $payload['iss'] : '';
        if ($iss !== 'https://accounts.google.com' && $iss !== 'accounts.google.com') {
            throw new RuntimeException('Invalid Google ID token issuer.');
        }

        // Validate audience
        $expectedClientId = $clientIdOverride ?? self::config()['client_id'];
        $aud = isset($payload['aud']) && is_string($payload['aud']) ? $payload['aud'] : '';
        if ($expectedClientId === '' || $aud === '' || !hash_equals($expectedClientId, $aud)) {
            throw new RuntimeException('Invalid Google ID token audience.');
        }

        // Validate expiration & issued-at
        $now = $nowOverride ?? time();
        $exp = isset($payload['exp']) && is_numeric($payload['exp']) ? (int) $payload['exp'] : 0;
        if ($exp <= 0 || ($now - self::CLOCK_SKEW) >= $exp) {
            throw new RuntimeException('Google ID token has expired.');
        }

        if (isset($payload['iat']) && is_numeric($payload['iat'])) {
            $iat = (int) $payload['iat'];
            if ($iat > ($now + self::CLOCK_SKEW)) {
                throw new RuntimeException('Google ID token issued-at timestamp is invalid.');
            }
        }

        // Validate nonce when present/expected
        if ($expectedNonce !== null) {
            $tokenNonce = isset($payload['nonce']) && is_string($payload['nonce']) ? $payload['nonce'] : '';
            if ($tokenNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
                throw new RuntimeException('Google ID token nonce mismatch.');
            }
        }

        // Validate subject & verified email
        $sub = isset($payload['sub']) && is_string($payload['sub']) ? trim($payload['sub']) : '';
        if ($sub === '' || strlen($sub) > 64) {
            throw new RuntimeException('Invalid Google account subject identifier.');
        }

        $emailVerified = $payload['email_verified'] ?? false;
        if ($emailVerified !== true && $emailVerified !== 'true') {
            throw new RuntimeException('Your Google account email address must be verified.');
        }

        $email = isset($payload['email']) && is_string($payload['email']) ? mb_strtolower(trim($payload['email'])) : '';
        if ($email === '' || mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Invalid email address returned by Google.');
        }

        $rawName = isset($payload['name']) && is_string($payload['name']) ? trim($payload['name']) : '';
        if ($rawName === '') {
            $given = isset($payload['given_name']) && is_string($payload['given_name']) ? trim($payload['given_name']) : '';
            $family = isset($payload['family_name']) && is_string($payload['family_name']) ? trim($payload['family_name']) : '';
            $rawName = trim($given . ' ' . $family);
        }
        if ($rawName === '') {
            $rawName = strstr($email, '@', true) ?: 'DocVault User';
        }
        $cleanName = mb_substr(preg_replace('/\s+/u', ' ', $rawName) ?? 'DocVault User', 0, 100);
        if (mb_strlen($cleanName) < 2) {
            $cleanName = 'DocVault User';
        }

        return [
            'google_id' => $sub,
            'email'     => $email,
            'name'      => $cleanName,
        ];
    }

    /**
     * Fetch Google's public JWKS keys (cached briefly in /tmp to minimize network calls).
     *
     * @return array<string, mixed>
     */
    private static function fetchJwks(bool $forceRefresh = false): array
    {
        $cacheFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'docvault_google_jwks.json';

        if (!$forceRefresh && is_file($cacheFile) && is_readable($cacheFile)) {
            $mtime = @filemtime($cacheFile);
            if ($mtime !== false && (time() - $mtime) < self::JWKS_CACHE_TTL) {
                $cached = json_decode((string) @file_get_contents($cacheFile), true);
                if (is_array($cached) && isset($cached['keys']) && is_array($cached['keys'])) {
                    return $cached;
                }
            }
        }

        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL extension is required to verify Google tokens.');
        }

        $ch = curl_init(self::JWKS_ENDPOINT);
        if ($ch === false) {
            throw new RuntimeException('Could not initialize Google JWKS request.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $raw = curl_exec($ch);
        $errNo = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errNo !== 0 || !is_string($raw) || $status !== 200) {
            error_log('DocVault Google JWKS fetch failed (HTTP ' . $status . ', curl ' . $errNo . ').');
            throw new RuntimeException('Could not verify Google signing keys.');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['keys']) || !is_array($decoded['keys'])) {
            throw new RuntimeException('Invalid Google JWKS response.');
        }

        @file_put_contents($cacheFile, $raw);
        return $decoded;
    }

    /**
     * @param array<string, mixed> $jwks
     * @return array<string, mixed>|null
     */
    private static function findJwkByKid(array $jwks, string $kid): ?array
    {
        $keys = $jwks['keys'] ?? [];
        if (!is_array($keys)) {
            return null;
        }
        foreach ($keys as $key) {
            if (
                is_array($key)
                && ($key['kty'] ?? '') === 'RSA'
                && isset($key['kid']) && is_string($key['kid'])
                && hash_equals($key['kid'], $kid)
                && isset($key['n'], $key['e']) && is_string($key['n']) && is_string($key['e'])
            ) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Convert an RSA JWK (modulus n, exponent e) to an X.509 SubjectPublicKeyInfo PEM string.
     *
     * @param array<string, mixed> $jwk
     */
    public static function jwkToRsaPublicKeyPem(array $jwk): string
    {
        $modulus = self::base64UrlDecode((string) ($jwk['n'] ?? ''));
        $exponent = self::base64UrlDecode((string) ($jwk['e'] ?? ''));

        if ($modulus === null || $modulus === '' || $exponent === null || $exponent === '') {
            throw new RuntimeException('Invalid RSA JWK parameters.');
        }

        // ASN.1 INTEGER is signed; prepend 0x00 if MSB is set
        if (ord($modulus[0]) > 0x7f) {
            $modulus = "\x00" . $modulus;
        }
        if (ord($exponent[0]) > 0x7f) {
            $exponent = "\x00" . $exponent;
        }

        $modulusAsn1 = "\x02" . self::asn1Length(strlen($modulus)) . $modulus;
        $exponentAsn1 = "\x02" . self::asn1Length(strlen($exponent)) . $exponent;
        $rsaPublicKey = "\x30" . self::asn1Length(strlen($modulusAsn1 . $exponentAsn1)) . $modulusAsn1 . $exponentAsn1;

        // BIT STRING wrapping RSAPublicKey (0 unused bits prefix)
        $bitString = "\x03" . self::asn1Length(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;

        // AlgorithmIdentifier for rsaEncryption (OID 1.2.840.113549.1.1.1 + NULL)
        $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

        $spki = "\x30" . self::asn1Length(strlen($algId . $bitString)) . $algId . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    private static function asn1Length(int $length): string
    {
        if ($length <= 0x7f) {
            return chr($length);
        }
        $temp = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($temp)) . $temp;
    }

    public static function base64UrlDecode(string $input): ?string
    {
        $remainder = strlen($input) % 4;
        if ($remainder > 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($input, '-_', '+/'), true);
        return is_string($decoded) ? $decoded : null;
    }
}
