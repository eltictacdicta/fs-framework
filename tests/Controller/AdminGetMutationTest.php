<?php
declare(strict_types=1);

namespace Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Controller\Concerns\ExtractsMethodBody;

/**
 * fs_controller sólo exige token CSRF en POST y la cookie de sesión es
 * SameSite=Lax: una acción que cambia datos por GET se dispara desde un enlace
 * externo. Análisis estático por lo mismo que AdminAuthorityGuardsTest.
 */
final class AdminGetMutationTest extends TestCase
{
    use ExtractsMethodBody;

    /**
     * Parámetros GET permitidos: sólo lectura o navegación.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function controllers(): array
    {
        return [
            'admin_home' => ['controller/admin_home.php', ['check4updates', 'install_system_updater', 'download_plugin', 'ajax', 'action']],
            'admin_users' => ['controller/admin_users.php', []],
            'admin_info' => ['controller/admin_info.php', []],
            'PluginActionHandler' => ['src/Core/PluginActionHandler.php', ['download_plugin']],
        ];
    }

    /**
     * @param list<string> $allowed
     */
    #[Test]
    #[DataProvider('controllers')]
    public function onlyReadOnlyParametersAreReadFromGet(string $file, array $allowed): void
    {
        $source = $this->source($file);
        preg_match_all('/INPUT_GET,\s*\'(\w+)\'|\$_(?:GET|REQUEST)\[\'(\w+)\'\]/', $source, $matches);
        $names = array_unique(array_filter([...$matches[1], ...$matches[2]]));

        $this->assertSame([], array_values(array_diff($names, $allowed)));
    }

    #[Test]
    public function installSystemUpdaterByGetOnlyAsksForConfirmation(): void
    {
        $body = $this->methodBody($this->source('controller/admin_home.php'), 'exec_actions');

        $this->assertMatchesRegularExpression(
            '/INPUT_GET, \'install_system_updater\'\)\) \{[^}]*confirm_install_updater = true;\s*return;/',
            $body
        );
    }

    #[Test]
    public function userActivationReadsOnlyThePostBody(): void
    {
        $this->assertStringNotContainsString(
            "fs_filter_input_req('senabled')",
            $this->source('controller/admin_user.php')
        );
    }

    #[Test]
    #[DataProvider('postGuardedMethods')]
    public function methodRejectsNonPostBeforeMutating(string $file, string $method, string $mutation): void
    {
        $body = $this->methodBody($this->source($file), $method);
        $this->assertMatchesRegularExpression(
            '/if \(!\$this->request->isMethod\(\'POST\'\)\) \{[^}]*return\b[^}]*\}.*' . preg_quote($mutation, '/') . '/s',
            $body
        );
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function postGuardedMethods(): array
    {
        return [
            'admin_info' => ['controller/admin_info.php', 'exec_previous_action', 'remove_all_action'],
            'admin_agentes' => ['controller/admin_agentes.php', 'delete_agente', '->delete()'],
        ];
    }

    #[Test]
    public function anAdminCannotDeleteTheirOwnUser(): void
    {
        $body = $this->methodBody($this->source('controller/admin_users.php'), 'delete_user');
        $guard = strpos($body, '$nu->nick === $this->user->nick');

        $this->assertNotFalse($guard);
        $this->assertLessThan(strpos($body, '$nu->delete()'), $guard);
    }

    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
    }
}
