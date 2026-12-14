<?php

declare(strict_types=1);

/**
 * HtmxFragments: the fragment responses of HtmxCrudController, usable by a
 * controller whose parent is already fixed (e.g. a plugin base controller).
 */

namespace Tests\Core;

use FSFramework\Controller\HtmxCrudController;
use FSFramework\Controller\HtmxFragments;
use FSFramework\Core\Kernel;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

#[CoversTrait(HtmxFragments::class)]
class HtmxFragmentsTest extends TestCase
{
    protected function setUp(): void
    {
        require_once FS_FOLDER . '/base/fs_controller.php';
        require_once FS_FOLDER . '/src/Controller/HtmxFragments.php';
        require_once FS_FOLDER . '/src/Controller/HtmxCrudConfig.php';
        require_once FS_FOLDER . '/src/Controller/HtmxCrudController.php';
        $this->resetKernel();
    }

    protected function tearDown(): void
    {
        $this->resetKernel();
    }

    #[Test]
    public function htmxCrudControllerTakesItsFragmentHelpersFromTheTrait(): void
    {
        $this->assertContains(HtmxFragments::class, (new ReflectionClass(HtmxCrudController::class))->getTraitNames());

        foreach (['renderPartial', 'buildFragment', 'renderFragment', 'noContentWithFlash', 'flashPayload', 'emit', 'requireHtmx'] as $metodo) {
            $declarado = (new ReflectionClass(HtmxCrudController::class))->getMethod($metodo)->getFileName();
            $this->assertStringEndsWith('HtmxFragments.php', (string) $declarado, $metodo . ' lives in the trait');
        }
    }

    #[Test]
    public function aPlainLegacyControllerRendersAFragmentThroughTheTrait(): void
    {
        $ctrl = $this->makeController();
        $ctrl->template = 'pagina_completa';

        $ctrl->fragmento('parcial', ['x' => 1]);

        $this->assertFalse($ctrl->template, 'the page template is not rendered after the fragment');
        $this->assertSame(['parcial', ['x' => 1]], $ctrl->renderizado);
        $this->assertSame(200, $ctrl->emitido['status']);
        $this->assertSame('<p>frag</p>', $ctrl->emitido['html']);
        $this->assertSame('nosniff', $ctrl->emitido['headers']['X-Content-Type-Options']);
        $this->assertArrayNotHasKey('HX-Trigger', $ctrl->emitido['headers']);
    }

    private function makeController(): object
    {
        Kernel::boot();

        return new class () extends \fs_controller {
            use HtmxFragments;

            public ?array $emitido = null;
            public ?array $renderizado = null;

            public function __construct()
            {
            }

            public function fragmento(string $parcial, array $params): void
            {
                $this->renderFragment($parcial, $params);
            }

            protected function renderPartial(string $partial, array $params = []): string
            {
                $this->renderizado = [$partial, $params];

                return '<p>frag</p>';
            }

            protected function emit(array $result): void
            {
                $this->template = false;
                $this->emitido = $result;
            }

            public function selects(): int { return 0; }
            public function transactions(): int { return 0; }
            public function duration(): string { return '0.000 s'; }
        };
    }

    private function resetKernel(): void
    {
        $prop = (new ReflectionClass(Kernel::class))->getProperty('instance');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }
}
