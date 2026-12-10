<?php

namespace App\Support;

/**
 * Collects the one-time plaintext passwords the demo-company seeders generate.
 *
 * The example companies used to ship fixed, published passwords (`Supervisor1!`,
 * `Operator1!`), so anyone could sign in to an installation that had loaded one.
 * The seeders now generate a random password per account and set
 * `force_password_change`, which means the password only exists for the length
 * of the seed run — nobody can read it back from the hash afterwards.
 *
 * Each seeder records the accounts it creates here; the controller that ran the
 * seed (onboarding or Settings → Data) reads them out and shows them to the
 * administrator once. The store is process-local and in memory only — it is
 * never persisted, logged or broadcast — and seeders run in-process via
 * `Artisan::call`, so the controller sees what the seeder recorded in the same
 * request.
 */
class DemoAccountCredentials
{
    /** @var array<int, array{username: string, name: string, role: string, password: string}> */
    private static array $accounts = [];

    /**
     * Discard anything recorded so far. A controller calls this before running
     * the seeders so a previous run in the same request can't leak in.
     */
    public static function reset(): void
    {
        self::$accounts = [];
    }

    public static function record(string $username, string $name, string $role, string $password): void
    {
        self::$accounts[] = compact('username', 'name', 'role', 'password');
    }

    /**
     * Everything recorded since the last reset.
     *
     * @return array<int, array{username: string, name: string, role: string, password: string}>
     */
    public static function all(): array
    {
        return self::$accounts;
    }
}
