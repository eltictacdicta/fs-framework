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

use FSFramework\Controller\HtmxFragments;
use FSFramework\Translation\FSTranslator;
use FSFramework\Translation\InterfaceCatalog;

/**
 * Traducciones de la interfaz: qué falta en el core, el tema y los plugins
 * activos, y edición de los textos. Lo editado se guarda en fs_translations,
 * no en los ficheros, y se puede descargar como YAML.
 */
#[\FSFramework\Attribute\AdminOnly]
class admin_translations extends fs_controller
{
    use HtmxFragments;

    private const PER_PAGE = 50;

    /** Páginas de plugins que traducen contenido: se enlazan si su plugin está activo. */
    private const CONTENT_PAGES = ['traducciones_catalogo' => 'catalogo-traducciones-titulo'];

    /** @var array<string, array<string, mixed>> */
    public array $sources = [];

    /** @var array{used: array<string, string>, available: array<string, string>} */
    public array $languages = ['used' => [], 'available' => []];

    public string $source = '';
    public string $locale = '';

    /** @var list<string> */
    public array $domains = [];

    /** @var array<string, mixed>|null ver partials/translations/editor.html.twig */
    public ?array $editor = null;

    /** @var array<string, string> página => clave de su título */
    public array $content_pages = [];

    public function __construct()
    {
        // The 4th argument is OBSOLETE and ignored: #[AdminOnly] is the gate.
        parent::__construct(__CLASS__, 'Traducciones', 'admin', FALSE, TRUE);
    }

    protected function private_core()
    {
        new fs_translation(); // crea la tabla la primera vez
        $request = $this->getRequest();
        $catalog = new InterfaceCatalog(FS_FOLDER);
        $this->sources = $catalog->sources();
        $this->languages = $catalog->languages();

        $source = (string) $request->query->get('source', '');
        $locale = (string) $request->query->get('locale', '');
        if (!isset($this->sources[$source], ($this->languages['used'] + $this->languages['available'])[$locale])) {
            $this->overview($catalog);

            return;
        }

        $this->source = $source;
        $this->locale = $locale;
        switch ((string) $request->query->get('action', '')) {
            case 'save':
                $this->save($catalog);
                break;
            case 'summary':
                $stats = $catalog->stats($source, $locale);
                $this->renderFragment('partials/translations/summary.html.twig', [
                    'total' => $stats['total'], 'faltan' => $stats['missing'], 'url_resumen' => $this->editor_url() . '&action=summary',
                ]);
                break;
            case 'export':
                $this->export($catalog, (string) $request->query->get('domain', 'messages'));
                break;
            default:
                $this->load_editor($catalog);
        }
    }

    private function overview(InterfaceCatalog $catalog): void
    {
        foreach (array_keys($this->sources) as $id) {
            $this->sources[$id]['total'] = 0;
            foreach (array_keys($this->languages['used']) as $locale) {
                $stats = $catalog->stats($id, (string) $locale);
                $this->sources[$id]['total'] = $stats['total'];
                $this->sources[$id]['missing'][$locale] = $stats['missing'];
            }
        }
        foreach ($GLOBALS['plugins'] ?? [] as $plugin) {
            foreach (self::CONTENT_PAGES as $name => $title) {
                // Por el fichero: fs_pages no la tiene hasta que se abre una vez.
                if (is_file(FS_FOLDER . '/plugins/' . $plugin . '/controller/' . $name . '.php')) {
                    $this->content_pages[$name] = $title;
                }
            }
        }
    }

    private function load_editor(InterfaceCatalog $catalog): void
    {
        $query = $this->getRequest()->query;
        $rows = $catalog->rows($this->source, $this->locale);
        $total = count($rows);
        $missing = count(array_filter(array_column($rows, 'falta')));
        $this->domains = array_values(array_unique(array_column($rows, 'dominio')));

        $text = trim((string) $query->get('query', ''));
        $onlyMissing = $query->get('ver', 'faltan') !== 'todo';
        $rows = array_filter($rows, static function (array $row) use ($text, $onlyMissing): bool {
            return (!$onlyMissing || $row['falta'])
                && ($text === '' || mb_stripos($row['etiqueta'] . ' ' . $row['origen'] . ' ' . $row['texto'], $text) !== false);
        });
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $page = min($pages, max(1, $query->getInt('pagina', 1)));

        $this->editor = [
            'filas' => array_map([$this, 'with_note'], array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE)),
            'total' => $total,
            'faltan' => $missing,
            'encontradas' => count($rows),
            'pagina' => $page,
            'paginas' => $pages,
            'query' => $text,
            'solo_faltan' => $onlyMissing,
            'idioma_nombre' => ($this->languages['used'] + $this->languages['available'])[$this->locale],
            'url' => $this->editor_url(),
            'campos' => ['page' => __CLASS__, 'source' => $this->source, 'locale' => $this->locale],
        ];
    }

    /** POST htmx: guarda un texto y devuelve su fila. */
    private function save(InterfaceCatalog $catalog): void
    {
        $post = $this->getRequest()->request;
        $row = $catalog->rows($this->source, $this->locale)[(string) $post->get('clave', '')] ?? null;
        if (!$this->getRequest()->isMethod('POST') || !$this->isCsrfValid() || $row === null) {
            $this->new_error_msg(FSTranslator::trans('translations-save-error'));
            $this->noContentWithFlash();

            return;
        }

        $text = trim((string) $post->get('texto', ''));
        $reference = $row['origen'] !== '' ? $row['origen'] : $row['fichero'];
        $wrong = $text === '' || $reference === '' ? [] : InterfaceCatalog::placeholder_errors($reference, $text);
        if ($wrong !== []) {
            $row['texto'] = $text;
            $row['error'] = FSTranslator::trans('translations-placeholder-error', ['%names%' => implode(', ', $wrong)]);
            $this->render_row($row);

            return;
        }

        $translation = new fs_translation();
        $translation->source = $this->source;
        $translation->domain = $row['dominio'];
        $translation->locale = $this->locale;
        $translation->translation_key = $row['etiqueta'];
        // Igual que el fichero: no hace falta personalizarlo.
        $translation->content = $text === $row['fichero'] ? '' : $text;
        if (!$translation->save()) {
            $row['texto'] = $text;
            $row['error'] = FSTranslator::trans('translations-save-error');
            $this->render_row($row);

            return;
        }

        $saved = $text !== '' ? $text : $row['fichero'];
        $this->render_row([
            'texto' => $saved,
            'falta' => $saved === '',
            'personalizada' => (string) $translation->content !== '',
            'guardada' => $saved !== '',
        ] + $row, ['fs:translation-saved' => true]);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $events
     */
    private function render_row(array $row, array $events = []): void
    {
        $this->renderFragment('partials/translations/row.html.twig', [
            'fila' => $this->with_note($row),
            'url_guardar' => $this->editor_url() . '&action=save',
        ], ['events' => $events]);
    }

    /**
     * El dominio solo se indica si no es el habitual, y «volver al original»
     * solo si el fichero trae un texto al que volver.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function with_note(array $row): array
    {
        return [
            'nota' => $row['dominio'] === 'messages' ? '' : $row['dominio'],
            'personalizada' => $row['personalizada'] && $row['fichero'] !== '',
        ] + $row;
    }

    private function export(InterfaceCatalog $catalog, string $domain): void
    {
        $domain = preg_replace('/\W/', '', $domain);
        $this->template = FALSE;
        header('Content-Type: application/yaml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $domain . '.' . $this->locale . '.yaml"');
        echo $catalog->yaml($this->source, $this->locale, $domain);
    }

    private function editor_url(): string
    {
        return $this->url() . '&source=' . rawurlencode($this->source) . '&locale=' . $this->locale;
    }
}
