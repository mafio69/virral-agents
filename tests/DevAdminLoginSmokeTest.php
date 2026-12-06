<?php

declare(strict_types=1);

namespace Tests;

use App\Dto\Auth\LoginInput;
use App\Exception\LoginRateLimitException;
use App\Exception\UnauthorizedException;
use App\Infrastructure\DataProtection\DataProtectionMigration;
use App\Infrastructure\DataProtection\SodiumDataCipher;
use App\Infrastructure\Database\MigrationRunner;
use App\Infrastructure\Mail\MailService;
use App\Repository\LoginAttemptRepository;
use App\Repository\UserRepository;
use App\Service\AuthService;
use App\Service\LoginAttemptLimiter;
use App\Service\PasswordResetLimiter;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Smoke test for the authentication stack and default development admin credentials
 * (admin@mafio.pl with a starter password matching bin/restore-dev-user.php).
 */
final class DevAdminLoginSmokeTest extends TestCase
{
    private const DEV_ADMIN_EMAIL = 'admin@mafio.pl';
    private const DEV_ADMIN_PASSWORD = 'DevStarterPassword123!';

    private PDO $pdo;
    private UserRepository $users;
    private AuthService $auth;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        (new MigrationRunner($this->pdo))->run();

        $cipher = new SodiumDataCipher(str_repeat('a', 64));
        (new DataProtectionMigration($this->pdo, $cipher))->initializeEmptyDatabase();

        $this->users = new UserRepository($this->pdo, $cipher);
        $attempts = new LoginAttemptRepository($this->pdo);
        $this->auth = new AuthService(
            userRepository: $this->users,
            mailService: new MailService('null://null'),
            appUrl: 'http://localhost:8585',
            logger: new NullLogger(),
            loginLimiter: new LoginAttemptLimiter($attempts, $cipher),
            passwordResetLimiter: new PasswordResetLimiter($attempts, $cipher),
        );
    }

    public function testLoginSucceedsWithDefaultDevAdminCredentials(): void
    {
        $this->restoreDefaultDevAdmin();

        $result = $this->auth->login(new LoginInput(self::DEV_ADMIN_EMAIL, self::DEV_ADMIN_PASSWORD), '127.0.0.1');

        self::assertGreaterThan(0, $result->userId);
        self::assertNotSame('', $result->token);
        self::assertSame($result->userId, $this->auth->validateToken($result->token));
        self::assertSame('admin', $this->auth->roleOf($result->userId));
    }

    public function testWrongPasswordIsRejectedAndRestoreClearsLockout(): void
    {
        $this->restoreDefaultDevAdmin();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $this->auth->login(new LoginInput(self::DEV_ADMIN_EMAIL, 'WrongPassword999!'), '127.0.0.1');
                self::fail('Expected UnauthorizedException for wrong password.');
            } catch (UnauthorizedException) {
                self::assertTrue(true);
            }
        }

        // 6th attempt must hit the rate limiter (HTTP 429).
        try {
            $this->auth->login(new LoginInput(self::DEV_ADMIN_EMAIL, self::DEV_ADMIN_PASSWORD), '127.0.0.1');
            self::fail('Expected LoginRateLimitException after 5 failed attempts.');
        } catch (LoginRateLimitException) {
            self::assertTrue(true);
        }

        // Running the restore procedure clears login_attempts and restores default access.
        $this->restoreDefaultDevAdmin();

        $result = $this->auth->login(new LoginInput(self::DEV_ADMIN_EMAIL, self::DEV_ADMIN_PASSWORD), '127.0.0.1');
        self::assertSame($result->userId, $this->auth->validateToken($result->token));
    }

    /** Mirrors bin/restore-dev-user.php on the in-memory database. */
    private function restoreDefaultDevAdmin(): void
    {
        $hash = password_hash(self::DEV_ADMIN_PASSWORD, PASSWORD_DEFAULT);
        $existing = $this->users->findByEmail(self::DEV_ADMIN_EMAIL);
        if ($existing === null) {
            $id = $this->users->createUser(self::DEV_ADMIN_EMAIL, $hash);
        } else {
            $id = (int) $existing['id'];
            $update = $this->pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
            $update->execute(['hash' => $hash, 'id' => $id]);
        }
        $this->users->verifyEmail($id);
        $this->pdo->prepare('DELETE FROM sessions WHERE user_id = :id')->execute(['id' => $id]);
        $this->pdo->exec('DELETE FROM login_attempts');
    }
}
