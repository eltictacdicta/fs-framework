<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

use FSFramework\Security\RememberMeTokens;
use FSFramework\Security\RememberMeTokenStore;
use FSFramework\Security\SessionPolicy;

/**
 * Tokens de sesión por equipo (tabla fs_user_tokens). Solo se guarda el sha256
 * de cada token. Usar la API de {@see RememberMeTokens}, no este modelo.
 */
class fs_user_token extends fs_model implements RememberMeTokenStore
{
    /** No reescribir last_used en cada petición: basta con una vez por hora. */
    private const TOUCH_EVERY = 3600;

    public function __construct()
    {
        parent::__construct('fs_user_tokens');
    }

    public function issue(string $nick, string $keyRef, string $userAgent, string $ip): string
    {
        $token = bin2hex(random_bytes(32));
        $now = time();

        // Lo caducado se limpia al emitir: es poco frecuente y no hace falta un cron.
        $this->db->exec('DELETE FROM fs_user_tokens WHERE ' . self::expiredSql($now) . ';');

        $ok = $this->db->exec('INSERT INTO fs_user_tokens (token_hash, nick, key_ref, user_agent, ip, created_at, last_used) VALUES (?, ?, ?, ?, ?, ' . $now . ', ' . $now . ');', NULL, [$this->bind_value(RememberMeTokens::hashOf($token)), $this->bind_value($nick), $this->bind_value($keyRef), $this->bind_value($userAgent), $this->bind_value($ip)]);

        return $ok ? $token : '';
    }

    public function isValid(string $nick, string $keyRef, string $token): bool
    {
        $tokenHash = RememberMeTokens::hashOf($token);
        $now = time();
        $rows = $this->db->select('SELECT key_ref, last_used FROM fs_user_tokens WHERE token_hash = ? AND nick = ? AND NOT (' . self::expiredSql($now) . ');', [$this->bind_value($tokenHash), $this->bind_value($nick)]);
        if (!$rows || !hash_equals((string) $rows[0]['key_ref'], $keyRef)) {
            return false;
        }

        if ($now - (int) $rows[0]['last_used'] >= self::TOUCH_EVERY) {
            $this->db->exec('UPDATE fs_user_tokens SET last_used = ' . $now . ' WHERE token_hash = ?;', NULL, [$this->bind_value($tokenHash)]);
        }

        return true;
    }

    public function isLive(string $nick, string $token): bool
    {
        return $this->liveRows('t.token_hash = ? AND t.nick = ?', [
            $this->bind_value(RememberMeTokens::hashOf($token)),
            $this->bind_value($nick),
        ]) !== [];
    }

    public function revoke(string $nick, string $tokenHash): bool
    {
        return (bool) $this->db->exec('DELETE FROM fs_user_tokens WHERE token_hash = ?'
            . ' AND nick = ?;', NULL, [$this->bind_value($tokenHash), $this->bind_value($nick)]);
    }

    public function revokeAll(string $nick): bool
    {
        return (bool) $this->db->exec('DELETE FROM fs_user_tokens WHERE nick = ?;', NULL, [$this->bind_value($nick)]);
    }

    public function active(?string $nick): array
    {
        $rows = $nick === null ? $this->liveRows('1 = 1') : $this->liveRows('t.nick = ?', [$this->bind_value($nick)]);

        return array_map(static fn($r) => [
            'token_hash' => (string) $r['token_hash'],
            'nick' => (string) $r['nick'],
            'user_agent' => (string) ($r['user_agent'] ?? ''),
            'ip' => (string) ($r['ip'] ?? ''),
            'created_at' => (int) $r['created_at'],
            'last_used' => (int) $r['last_used'],
        ], $rows);
    }

    /**
     * Tokens sin caducar de usuarios activos, atados a su contraseña vigente.
     * Esto no depende de que el borrado al cambiar la contraseña o desactivar
     * haya funcionado: la fila puede quedar, pero ya no cuenta.
     *
     * @param list<mixed> $params valores de los ? de $where
     * @return list<array<string, mixed>>
     */
    private function liveRows(string $where, array $params = []): array
    {
        $rows = $this->db->select('SELECT t.token_hash, t.nick, t.key_ref, t.user_agent, t.ip, t.created_at, t.last_used, u.password'
            . ' FROM fs_user_tokens t JOIN fs_users u ON u.nick = t.nick'
            . ' WHERE ' . $where . ' AND u.enabled = TRUE'
            . ' AND NOT (' . self::expiredSql(time(), 't.') . ') ORDER BY t.last_used DESC;', $params) ?: [];

        return array_values(array_filter($rows, static fn($r) => hash_equals(
            (string) $r['key_ref'],
            RememberMeTokens::keyFor((object) ['password' => $r['password']])
        )));
    }

    /** Caducado: sin uso durante la vida de la cookie, o más viejo que el máximo absoluto. */
    private static function expiredSql(int $now, string $alias = ''): string
    {
        return $alias . 'last_used < ' . ($now - SessionPolicy::getRememberMeCookieLifetime())
            . ' OR ' . $alias . 'created_at < ' . ($now - RememberMeTokens::maxAge());
    }

    public function exists()
    {
        return FALSE;
    }

    public function save()
    {
        return FALSE;
    }

    public function delete()
    {
        return FALSE;
    }
}
