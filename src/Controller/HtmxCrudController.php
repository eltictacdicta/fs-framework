<?php

declare(strict_types=1);

namespace FSFramework\Controller;

/**
 * HTMX-first fragment controller base (HCS-13, HCS-14, HCS-15, CRD-01).
 *
 * Extends \fs_controller (NOT final — legacy + PSR-4 children).
 * Provides buildFragment() as a pure unit-testable core, plus render* methods
 * that emit responses via template=false + echo — zero index.php changes.
 */
class HtmxCrudController extends \fs_controller
{
    use HtmxFragments;

    protected HtmxCrudConfig $crud;

    /**
     * Fluent config root for the CRUD view.
     */
    protected function crud(string $view): HtmxCrudConfig
    {
        if (!isset($this->crud)) {
            $this->crud = new HtmxCrudConfig();
        }
        return $this->crud;
    }

    /**
     * URL for the no-htmx PRG fallback redirect.
     * Subclasses override to append persistent list params (e.g. codtarifa).
     */
    protected function listUrl(): string
    {
        return $this->url();
    }

    /**
     * Render a single row fragment (for toggle actions).
     */
    protected function renderRowFragment(object $row, array $params = [], array $options = []): void
    {
        $partial = $this->crud->getRowPartial() ?? '';
        $html = $this->renderPartial($partial, ['row' => $row] + $params);
        $result = $this->buildFragment($html, $options + [
            'flash' => $this->flashPayload(),
        ]);
        $this->emit($result);
    }

    /**
     * Render a tbody fragment (for structural changes: save, add, delete, reorder).
     */
    protected function renderTbodyFragment(array $rows, array $options = []): void
    {
        $partial = $this->crud->getRowPartial() ?? '';
        $html = '';
        foreach ($rows as $row) {
            $html .= $this->renderPartial($partial, ['row' => $row]);
        }
        $result = $this->buildFragment($html, $options + [
            'flash' => $this->flashPayload(),
        ]);
        $this->emit($result);
    }
}
