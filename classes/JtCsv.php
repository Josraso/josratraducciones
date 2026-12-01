<?php
/**
 * Josra Traducciones - exportar e importar en CSV (UTF-8 con BOM, separado por «;», se abre bien en Excel y LibreOffice).
 *
 * Columnas:
 *   elemento    tema | backoffice | correos | nombre del módulo
 *   idioma      iso del idioma de la tienda (es, en, fr, pt…)
 *   original    texto original: no tocar
 *   traduccion  lo que se quiere que se vea (vacío = sin traducir; al importar, vacío no cambia nada)
 *   tipo, dominio, archivo   datos internos de PrestaShop para saber dónde guardarlo: no tocar
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JtCsv
{
    public static $columns = ['elemento', 'idioma', 'original', 'traduccion', 'tipo', 'dominio', 'archivo'];

    protected static function elementOf(array $e)
    {
        switch ($e['t']) {
            case 'shop':
                return 'tema';
            case 'admin':
                return 'backoffice';
            case 'mail':
                return 'correos';
        }

        return $e['m'];
    }

    /* ------------------------------------------------------------------ */
    /*  Exportar: todos los textos de lo elegido con su traducción actual  */
    /* ------------------------------------------------------------------ */

    /** @return array [nombre de archivo, contenido, filas] */
    public static function export($sel, $idLang)
    {
        @set_time_limit(300);
        $c = JtCatalog::get();
        $langs = $idLang ? [JtStore::lang($idLang)] : array_values(JtStore::languages());
        $langs = array_values(array_filter($langs));
        if (!$langs) {
            throw new Exception('Idioma no válido.');
        }
        $sorted = [];
        foreach ($c['entries'] as $uid => $e) {
            if (JtStore::inSel($e, $sel)) {
                $sorted[$uid] = $e;
            }
        }
        if (!$sorted) {
            throw new Exception('No hay textos en «' . JtStore::selName($sel) . '».');
        }
        uasort($sorted, function ($a, $b) {
            return strcmp($a['t'] . '|' . $a['d'] . '|' . $a['s'] . '|' . Tools::strtolower($a['o']), $b['t'] . '|' . $b['d'] . '|' . $b['s'] . '|' . Tools::strtolower($b['o']));
        });
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, self::$columns, ';', '"', '\\');
        $n = 0;
        foreach ($langs as $lang) {
            foreach ($sorted as $e) {
                $st = JtStore::state($e, $lang);
                fputcsv($fh, [
                    self::elementOf($e),
                    $lang['iso'],
                    $e['o'],
                    $st['missing'] ? '' : ($st['cur'] !== '' ? $st['cur'] : $e['o']),
                    $e['t'],
                    $e['t'] === 'legacy' ? '' : JtCatalog::dotted($e['d']),
                    $e['t'] === 'legacy' ? $e['s'] : '',
                ], ';', '"', '\\');
                ++$n;
            }
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        $slug = preg_replace('/[^a-z0-9_-]+/', '_', Tools::strtolower(strpos($sel, 'm:') === 0 ? substr($sel, 2) : ($sel === 'theme' ? 'tema' : $sel)));
        $name = 'traducciones_' . $slug . '_' . (count($langs) === 1 ? $langs[0]['iso'] : 'idiomas') . '_' . date('Ymd_His') . '.csv';

        return [$name, $csv, $n];
    }

    /* ------------------------------------------------------------------ */
    /*  Importar                                                           */
    /* ------------------------------------------------------------------ */

    /** lee el CSV (separador «;», «,» o tabulador según la cabecera); @return array filas */
    public static function parse($file)
    {
        $raw = (string) @file_get_contents($file);
        if ($raw === '') {
            throw new Exception('El archivo está vacío o no se ha podido leer.');
        }
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
            $raw = substr($raw, 3);
        } elseif (!preg_match('//u', $raw)) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'); // guardado en ANSI por Excel
        }
        $first = (string) strtok($raw, "\n");
        $delims = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
        arsort($delims);
        $delim = key($delims);
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, $raw);
        rewind($fh);
        $head = (array) fgetcsv($fh, 0, $delim, '"', '\\');
        $alias = ['traducción' => 'traduccion', 'módulo' => 'modulo', 'apartado' => 'tipo'];
        foreach ($head as $i => $h) {
            $h = Tools::strtolower(trim((string) $h));
            $head[$i] = isset($alias[$h]) ? $alias[$h] : $h;
        }
        foreach (['idioma', 'original', 'traduccion'] as $need) {
            if (!in_array($need, $head, true)) {
                fclose($fh);
                throw new Exception('Al CSV le falta la columna «' . $need . '». La primera fila tiene que ser: ' . implode(';', self::$columns) . ' (exporte uno y úselo de plantilla).');
            }
        }
        $rows = [];
        $line = 1;
        while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
            ++$line;
            if (!array_filter((array) $r, function ($x) { return trim((string) $x) !== ''; })) {
                continue;
            }
            $a = ['_line' => $line, 'elemento' => '', 'tipo' => '', 'dominio' => '', 'archivo' => '', 'modulo' => ''];
            foreach ($head as $i => $h) {
                $a[$h] = isset($r[$i]) ? (string) $r[$i] : '';
            }
            $rows[] = $a;
        }
        fclose($fh);

        return $rows;
    }

    /** entrada del catálogo (o una nueva) para una fila del CSV; @return array|string entrada o motivo del error */
    protected static function entryFor(array $r, array $c)
    {
        $orig = (string) $r['original'];
        $tipo = Tools::strtolower(trim($r['tipo']));
        $elem = trim($r['elemento']);
        $module = trim($r['modulo']) !== '' ? trim($r['modulo']) : $elem;
        $domain = JtCatalog::dotless(trim($r['dominio']));
        if ($tipo === 'legacy' || ($tipo === '' && $domain === '' && !in_array(Tools::strtolower($elem), ['tema', 'backoffice', 'correos'], true))) {
            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $module)) {
                return 'falta el módulo en la columna «elemento».';
            }
            if (!is_dir(_PS_MODULE_DIR_ . $module)) {
                return 'el módulo «' . $module . '» no está en esta tienda.';
            }
            $src = trim($r['archivo']) !== '' ? Tools::strtolower(trim($r['archivo'])) : $module;
            $uid = JtCatalog::uid('legacy', $module, $module, $src, $orig);
            if (isset($c['entries'][$uid])) {
                return $c['entries'][$uid];
            }
            // otro archivo del mismo módulo con el mismo texto
            foreach ($c['entries'] as $e) {
                if ($e['t'] === 'legacy' && $e['m'] === $module && $e['o'] === $orig && trim($r['archivo']) === '') {
                    return $e;
                }
            }

            return ['t' => 'legacy', 'd' => $module, 'm' => $module, 's' => $src, 'o' => $orig, 'k' => JtCatalog::legacyKey($module, $src, $orig), 'new' => true];
        }
        if ($domain === '') {
            return 'falta la columna «dominio» (exporte un CSV desde el módulo y úselo de plantilla).';
        }
        $sec = JtCatalog::sectionOf($domain);
        if ($sec === '') {
            return 'el dominio «' . $r['dominio'] . '» no se traduce desde aquí.';
        }
        $mod = $sec === 'module' ? JtCatalog::moduleOfDomain($domain) : '';
        $uid = JtCatalog::uid($sec, $domain, $mod, '', $orig);
        if (isset($c['entries'][$uid])) {
            return $c['entries'][$uid];
        }

        return ['t' => $sec, 'd' => $domain, 'm' => $mod, 's' => '', 'o' => $orig, 'k' => '', 'new' => true];
    }

    /**
     * @param bool $overwrite también cambiar lo que ya tiene traducción
     *
     * @return array [notas, guardadas]
     */
    public static function import($file, $overwrite, $label = 'archivo')
    {
        @set_time_limit(600);
        $rows = self::parse($file);
        if (!$rows) {
            throw new Exception('El CSV no trae ninguna fila de datos.');
        }
        $c = JtCatalog::get();
        $theme = JtStore::shopTheme();
        $errors = [];
        $empty = $already = $same = $saved = 0;
        $added = false;
        $byLang = [];
        foreach ($rows as $r) {
            $value = (string) $r['traduccion'];
            if (trim($value) === '') {
                ++$empty;
                continue;
            }
            if ((string) $r['original'] === '') {
                $errors[] = 'Línea ' . $r['_line'] . ': falta el texto original.';
                continue;
            }
            $idLang = JtStore::idLangByIso($r['idioma']);
            if (!$idLang) {
                $errors[] = 'Línea ' . $r['_line'] . ': el idioma «' . $r['idioma'] . '» no está instalado en esta tienda.';
                continue;
            }
            $e = self::entryFor($r, $c);
            if (is_string($e)) {
                $errors[] = 'Línea ' . $r['_line'] . ': ' . $e;
                continue;
            }
            $byLang[$idLang][] = ['e' => $e, 'v' => $value];
        }

        $batches = [];
        foreach ($byLang as $idLang => $list) {
            $lang = JtStore::lang($idLang);
            $batch = JtStore::newBatch('import', '', $idLang, 'CSV ' . basename((string) $label) . ($overwrite ? ' (sobrescribiendo)' : ' (solo lo que faltaba)'));
            $batches[] = $batch;
            $legacy = [];
            foreach ($list as $it) {
                $e = $it['e'];
                $st = JtStore::state($e, $lang);
                if ($st['cur'] === $it['v']) {
                    ++$same;
                    continue;
                }
                if (!$overwrite && !$st['missing']) {
                    ++$already;
                    continue;
                }
                if (!empty($e['new'])) {
                    $added = true;
                }
                if ($e['t'] === 'legacy') {
                    $legacy[$e['m']][Tools::strtolower($e['k'])] = $it;
                    continue;
                }
                $th = $e['t'] === 'shop' ? $theme : null;
                $old = JtStore::setDb($idLang, $e['d'], $e['o'], $th, $it['v']);
                if ($old === $it['v']) {
                    ++$same;
                    continue;
                }
                JtStore::logRow($batch, ['store' => 'db', 'id_lang' => $idLang, 'domain' => $e['d'], 'theme' => $th, 'module' => $e['m'], 'iso' => $lang['iso'], 'lkey' => '', 'original' => $e['o'], 'old' => $old, 'new' => $it['v']]);
                ++$saved;
            }
            foreach ($legacy as $module => $items) {
                $changes = [];
                foreach ($items as $k => $it) {
                    $changes[$k] = $it['v'];
                }
                try {
                    $olds = JtStore::writeLegacy($module, $lang['iso'], $changes);
                } catch (Exception $ex) {
                    $errors[] = $module . ': ' . $ex->getMessage();
                    continue;
                }
                foreach ($items as $k => $it) {
                    $old = isset($olds[$k]) ? $olds[$k] : null;
                    if ($old === $it['v']) {
                        ++$same;
                        continue;
                    }
                    JtStore::logRow($batch, ['store' => 'legacy', 'id_lang' => $idLang, 'domain' => '', 'theme' => null, 'module' => $module, 'iso' => $lang['iso'], 'lkey' => $k, 'original' => $it['e']['o'], 'old' => $old, 'new' => $it['v']]);
                    ++$saved;
                }
            }
        }
        if ($saved) {
            JtStore::clearCache();
            JtStore::forgetDb();
        }
        if ($added) {
            JtCatalog::get(true); // textos que no estaban en el catálogo: que salgan en la tabla
        }
        $notes = ['Importadas ' . $saved . ' traducciones' . ($saved && $batches ? ' (lote' . (count($batches) > 1 ? 's' : '') . ' n.º ' . implode(', ', $batches) . ', se puede deshacer)' : '') . '.'];
        if ($same) {
            $notes[] = $same . ' ya estaban exactamente igual en la tienda.';
        }
        if ($already) {
            $notes[] = $already . ' no se han tocado porque ya tenían traducción (marque «Sobrescribir lo que ya está traducido» para ponerles la del archivo).';
        }
        if ($empty) {
            $notes[] = $empty . ' filas con la traducción vacía (no cambian nada).';
        }
        if ($errors) {
            $notes[] = count($errors) . ' con error:';
            foreach (array_slice($errors, 0, 50) as $er) {
                $notes[] = '· ' . $er;
            }
            if (count($errors) > 50) {
                $notes[] = '· … y ' . (count($errors) - 50) . ' más.';
            }
        }

        return [$notes, $saved];
    }
}
