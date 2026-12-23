<?php

declare(strict_types=1);

namespace StockBridge\Http;

use StockBridge\Domain\Problem;
use StockBridge\Infrastructure\Db;

final class Auth
{
    public function __construct(private Db $db)
    {
    }

    public function login(string $login, string $password, string $ip): array
    {
        $this->db->run('INSERT INTO attempts VALUES(?,1,NOW()) ON DUPLICATE KEY UPDATE hits=IF(started<NOW()-INTERVAL 5 MINUTE,1,hits+1),started=IF(hits=1,NOW(),started)', [$ip]);
        if ($this->db->one('SELECT hits FROM attempts WHERE ip=?', [$ip])['hits'] > 10) {
            throw new Problem('Try again in five minutes', 429);
        }
        $u = $this->db->one('SELECT * FROM users WHERE login=?', [$login]);
        if (!$u || !password_verify($password, $u['password'])) {
            $this->db->audit('login.failed', 'session');

            throw new Problem('Invalid credentials', 401);
        }
        $this->db->run('DELETE FROM attempts WHERE ip=?', [$ip]);
        $this->db->actor = $u['login'];
        $this->db->audit('login', $u['id']);
        session_regenerate_id(true);
        $_SESSION = ['id' => $u['id'], 'csrf' => bin2hex(random_bytes(24))];
        unset($u['password']);

        return $u;
    }

    public function user(bool $api): array
    {
        if ($api) {
            $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            if (!preg_match('/^Bearer ([0-9a-f]{64})$/iD', $header, $matches)) {
                throw new Problem('Authentication required', 401);
            }
            $u = $this->db->one(
                'SELECT u.id, login, role, t.id token FROM users u JOIN api_tokens t ON t.user_id=u.id WHERE digest=?',
                [hash('sha256', $matches[1])]
            );
        } else {
            $u = $this->db->one('SELECT id,login,role FROM users WHERE id=?', [$_SESSION['id'] ?? 0]);
        }
        if (!$u) {
            throw new Problem('Authentication required', 401);
        }
        $this->db->actor = $u['login'];

        return $u;
    }

    public function token(int $id): string
    {
        return $this->db->tx(function () use ($id): string {
            $token = bin2hex(random_bytes(32));
            $this->db->run('INSERT INTO api_tokens(user_id,digest) VALUES(?,?)', [$id, hash('sha256', $token)]);
            $this->db->audit('token.created', $id);

            return $token;
        });
    }
}
