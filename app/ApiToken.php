<?php
declare(strict_types=1);

namespace App;

/**
 * Bearer-token authentication for the JSON API (Stage 12).
 *
 * Tokens are minted by bin/create-api-token.php. Only the SHA-256 hash is
 * stored; the plaintext is shown once at creation. A token is usable only
 * while both the token row and its owning admin are active.
 */
final class ApiToken
{
    /**
     * Resolve the request's `Authorization: Bearer <token>` header to an active
     * token row (joined to an active admin). Updates last_used_at on success.
     * Returns null when the header is absent/malformed or the token is unknown,
     * disabled, or owned by a disabled admin.
     *
     * @return array{id:int,admin_id:int,can_write:int,label:string}|null
     */
    public static function authenticate(): ?array
    {
        $plaintext = self::bearerFromRequest();
        if ($plaintext === null) {
            return null;
        }

        $row = Db::row(
            'SELECT t.id, t.admin_id, t.can_write, t.label
               FROM api_tokens t
               JOIN admins a ON a.id = t.admin_id
              WHERE t.token_hash = :h
                AND t.is_active = 1
                AND a.is_active = 1',
            ['h' => self::hashToken($plaintext)]
        );
        if ($row === null) {
            return null;
        }

        Db::exec(
            'UPDATE api_tokens SET last_used_at = :t WHERE id = :id',
            ['t' => Db::now(), 'id' => (int) $row['id']]
        );

        return [
            'id'        => (int) $row['id'],
            'admin_id'  => (int) $row['admin_id'],
            'can_write' => (int) $row['can_write'],
            'label'     => (string) $row['label'],
        ];
    }

    /** Single source of truth for how a token plaintext maps to its stored hash. */
    public static function hashToken(string $plaintext): string
    {
        return hash('sha256', $plaintext);
    }

    /**
     * Extract the bearer token from the request. Prefers $_SERVER, but falls
     * back to apache_request_headers() because some Apache/mod_php setups drop
     * the Authorization header from the CGI environment.
     */
    private static function bearerFromRequest(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $header = (string) $value;
                    break;
                }
            }
        }
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m)) {
            return null;
        }
        return $m[1];
    }
}
