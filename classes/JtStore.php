<?php
/**
 * Josra Traducciones - lectura de la traducción actual, guardado, lotes y deshacer.
 *
 * Dónde se guarda cada apartado (igual que lo hace PrestaShop desde Internacional > Traducciones):
 *   shop              tabla translation, con el tema activo (o sin tema, «todos los temas», según la configuración)
 *   module/admin/mail tabla translation, sin tema
 *   legacy            modules/<módulo>/translations/<iso>.php
 * Cada cambio queda en un lote (jt_batch / jt_batch_row) con el valor anterior, para poder deshacerlo.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JtStore
{
    const PAGE = 50;

    protected static $db = [];

    protected static $sectionNames = [
        'shop' => 'Tienda y tema',
        'module' => 'Módulos (sistema nuevo)',
        'legacy' => 'Módulos (sistema antiguo)',
        'admin' => 'Back-office',
        'mail' => 'Correos',
    ];

    public static function sectionName($s)
    {
        return isset(self::$sectionNames[$s]) ? self::$sectionNames[$s] : ($s === '' ? 'Varios' : $s);
    }

    public static function sections()
    {
        return self::$sectionNames;
    }

    /* ------------------------------------------------------------------ */
    /*  Idiomas                                                            */
    /* ------------------------------------------------------------------ */

    public static function languages()
    {
        $out = [];
        foreach (Language::getLanguages(false) as $l) {
            $locale = isset($l['locale']) && $l['locale'] ? $l['locale'] : (isset($l['language_code']) ? $l['language_code'] : $l['iso_code']);
            if (strpos($locale, '-') !== false) {
                $p = explode('-', $locale);
                $locale = Tools::strtolower($p[0]) . '-' . Tools::strtoupper($p[1]);
            }
            $out[(int) $l['id_lang']] = ['id' => (int) $l['id_lang'], 'iso' => Tools::strtolower($l['iso_code']), 'locale' => $locale, 'name' => $l['name'], 'active' => (int) $l['active']];
        }

        return $out;
    }

    public static function lang($idLang)
    {
        $l = self::languages();

        return isset($l[(int) $idLang]) ? $l[(int) $idLang] : null;
    }

    public static function idLangByIso($iso)
    {
        foreach (self::languages() as $l) {
            if ($l['iso'] === Tools::strtolower(trim((string) $iso))) {
                return $l['id'];
            }
        }

        return 0;
    }

    /* ------------------------------------------------------------------ */
    /*  Traducción actual de un texto                                      */
    /* ------------------------------------------------------------------ */

    protected static function dbFor($idLang)
    {
        if (!isset(self::$db[$idLang])) {
            self::$db[$idLang] = JtCatalog::dbTranslations($idLang);
        }

        return self::$db[$idLang];
    }

    public static function forgetDb($idLang = null)
    {
        if ($idLang === null) {
            self::$db = [];
        } else {
            unset(self::$db[(int) $idLang]);
        }
    }

    /** idioma en que está escrito el original */
    public static function sourceLang(array $e)
    {
        if ($e['t'] === 'legacy') {
            $forced = (string) Configuration::get('JT_LEGACY_SRC');
            if ($forced !== '' && $forced !== 'auto') {
                return $forced;
            }
            $c = JtCatalog::get();
            if (isset($c['legacy_lang'][$e['m']])) {
                return $c['legacy_lang'][$e['m']];
            }
        }

        return 'en';
    }

    /** tema donde se guardan los textos de la tienda (null = todos los temas) */
    public static function shopTheme()
    {
        $th = JtCatalog::themes();

        return Configuration::get('JT_SHOP_SCOPE') === 'all' || $th['active'] === '' ? null : $th['active'];
    }

    /**
     * @return array cur (traducción que se ve), from (de dónde sale), mine (está guardada por la tienda), missing, parent (solo en el tema padre)
     */
    public static function state(array $e, array $lang)
    {
        $o = $e['o'];
        $cur = '';
        $from = '';
        $mine = false;
        $parent = false;
        if ($e['t'] === 'legacy') {
            $tr = JtCatalog::legacyTranslations($e['m'], $lang['iso']);
            $k = Tools::strtolower($e['k']);
            if (isset($tr[$k]) && $tr[$k] !== '') {
                $cur = $tr[$k];
                $from = 'guardada en el módulo';
                $mine = true;
            }
        } else {
            $db = self::dbFor($lang['id']);
            $th = JtCatalog::themes();
            $rows = isset($db[$e['d']][$o]) ? $db[$e['d']][$o] : [];
            if ($e['t'] === 'shop' && $th['active'] !== '' && isset($rows[$th['active']]) && $rows[$th['active']] !== '') {
                $cur = $rows[$th['active']];
                $from = 'guardada en el tema ' . $th['active'];
                $mine = true;
            } elseif (isset($rows['']) && $rows[''] !== '') {
                $cur = $rows[''];
                $from = 'guardada para todos los temas';
                $mine = true;
            } else {
                $pack = JtCatalog::pack($lang['locale']);
                if (isset($pack[$e['d']][$o]) && $pack[$e['d']][$o] !== '') {
                    $cur = $pack[$e['d']][$o];
                    $from = 'traducción de PrestaShop';
                }
            }
            if ($e['t'] === 'shop' && $th['parent'] !== '' && isset($rows[$th['parent']]) && !isset($rows[$th['active']])) {
                $parent = $rows[$th['parent']];
            }
        }
        $src = self::sourceLang($e);
        $missing = !JtDeepl::sameLang($lang['iso'], $src) && ($cur === '' || $cur === $o);
        if (!$missing && $cur === '') {
            $cur = $o; // el original ya está en este idioma: se ve tal cual
            $from = 'texto original';
        }

        return ['cur' => $cur, 'from' => $from, 'mine' => $mine, 'missing' => $missing, 'parent' => $parent];
    }

    /* ------------------------------------------------------------------ */
    /*  Qué se traduce: el tema, el back-office, los correos o un módulo    */
    /* ------------------------------------------------------------------ */

    /** ¿la entrada es de lo elegido? theme | admin | mail | m:<módulo> (sus dos sistemas juntos) */
    public static function inSel(array $e, $sel)
    {
        if ($sel === 'theme') {
            return $e['t'] === 'shop';
        }
        if ($sel === 'admin' || $sel === 'mail') {
            return $e['t'] === $sel;
        }
        if (strpos($sel, 'm:') === 0) {
            return ($e['t'] === 'module' || $e['t'] === 'legacy') && $e['m'] === substr($sel, 2);
        }

        return false;
    }

    /** nombre de lo elegido */
    public static function selName($sel)
    {
        if ($sel === 'theme') {
            $th = JtCatalog::themes();

            return 'Tema ' . $th['active'];
        }
        if ($sel === 'admin') {
            return 'Back-office';
        }
        if ($sel === 'mail') {
            return 'Correos';
        }
        if (strpos($sel, 'm:') === 0) {
            return 'Módulo ' . substr($sel, 2);
        }

        return isset(self::$sectionNames[$sel]) ? self::$sectionNames[$sel] : ($sel === '' ? 'Varios' : $sel);
    }

    public static function validSel($sel)
    {
        return in_array($sel, ['theme', 'admin', 'mail'], true) || preg_match('/^m:[a-zA-Z0-9_-]+$/', (string) $sel);
    }

    /** lista para el desplegable: tema, back-office, correos y cada módulo instalado con sus textos */
    public static function selections()
    {
        $c = JtCatalog::get();
        $n = ['theme' => 0, 'admin' => 0, 'mail' => 0];
        $mods = [];
        foreach ($c['entries'] as $e) {
            if ($e['t'] === 'shop') {
                ++$n['theme'];
            } elseif ($e['t'] === 'admin' || $e['t'] === 'mail') {
                ++$n[$e['t']];
            } elseif ($e['m'] !== '') {
                $mods[$e['m']] = isset($mods[$e['m']]) ? $mods[$e['m']] + 1 : 1;
            }
        }
        $th = JtCatalog::themes();
        $out = [
            ['v' => 'theme', 'l' => 'Tema ' . $th['active'] . ($th['parent'] !== '' ? ' (hijo de ' . $th['parent'] . ')' : ''), 'n' => $n['theme'], 'g' => ''],
            ['v' => 'admin', 'l' => 'Back-office', 'n' => $n['admin'], 'g' => ''],
            ['v' => 'mail', 'l' => 'Correos', 'n' => $n['mail'], 'g' => ''],
        ];
        $installed = array_flip(JtCatalog::installedModules());
        $list = [];
        foreach ($mods as $m => $count) {
            if (isset($installed[$m])) {
                $label = JtCatalog::moduleLabel($m);
                $list[] = ['v' => 'm:' . $m, 'l' => $label . ($label !== $m ? ' — ' . $m : ''), 'n' => $count, 'g' => 'Módulos'];
            }
        }
        usort($list, function ($a, $b) { return strcasecmp($a['l'], $b['l']); });

        return array_merge($out, $list);
    }

    /* ------------------------------------------------------------------ */
    /*  Listado                                                            */
    /* ------------------------------------------------------------------ */

    /**
     * @param array $f filter (all|missing|mine), q, page
     */
    public static function listing($sel, $idLang, array $f)
    {
        $lang = self::lang($idLang);
        if (!$lang) {
            throw new Exception('Idioma no válido.');
        }
        $c = JtCatalog::get();
        $filter = isset($f['filter']) ? (string) $f['filter'] : 'all';
        $q = isset($f['q']) ? Tools::strtolower(trim((string) $f['q'])) : '';
        $page = max(1, isset($f['page']) ? (int) $f['page'] : 1);
        $rows = [];
        $stats = ['total' => 0, 'missing' => 0, 'done' => 0, 'mine' => 0, 'parent' => 0, 'chars_missing' => 0];
        foreach ($c['entries'] as $uid => $e) {
            if (!self::inSel($e, $sel)) {
                continue;
            }
            $st = self::state($e, $lang);
            ++$stats['total'];
            if ($st['missing']) {
                ++$stats['missing'];
                $stats['chars_missing'] += Tools::strlen($e['o']);
            } else {
                ++$stats['done'];
            }
            if ($st['mine']) {
                ++$stats['mine'];
            }
            if ($st['parent'] !== false) {
                ++$stats['parent'];
            }
            if (($filter === 'missing' && !$st['missing']) || ($filter === 'mine' && !$st['mine'])) {
                continue;
            }
            if ($q !== '' && strpos(Tools::strtolower($e['o']), $q) === false && strpos(Tools::strtolower($st['cur']), $q) === false) {
                continue;
            }
            $rows[] = [
                'uid' => $uid,
                'o' => $e['o'],
                'sort' => $e['t'] . '|' . $e['d'] . '|' . $e['s'] . '|' . Tools::strtolower($e['o']),
                'cur' => $st['cur'],
                'from' => $st['from'],
                'mine' => $st['mine'],
                'missing' => $st['missing'],
                'parent' => $st['parent'] === false ? null : $st['parent'],
            ];
        }
        usort($rows, function ($a, $b) { return strcmp($a['sort'], $b['sort']); });
        $found = count($rows);

        return [
            'rows' => array_slice($rows, ($page - 1) * self::PAGE, self::PAGE),
            'found' => $found,
            'page' => $page,
            'pages' => max(1, (int) ceil($found / self::PAGE)),
            'stats' => $stats,
            'src_lang' => strpos($sel, 'm:') === 0 ? self::sourceLang(['t' => 'legacy', 'm' => substr($sel, 2)]) : 'en',
        ];
    }

    /** uids sin traducir de lo elegido (con la búsqueda si la hay) */
    public static function missingUids($sel, $idLang, array $f, $limit = 50000)
    {
        $lang = self::lang($idLang);
        $c = JtCatalog::get();
        $q = isset($f['q']) ? Tools::strtolower(trim((string) $f['q'])) : '';
        $out = [];
        $chars = 0;
        foreach ($c['entries'] as $uid => $e) {
            if (!self::inSel($e, $sel) || ($q !== '' && strpos(Tools::strtolower($e['o']), $q) === false)) {
                continue;
            }
            $st = self::state($e, $lang);
            if ($st['missing']) {
                $out[] = $uid;
                $chars += Tools::strlen($e['o']);
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return [$out, $chars];
    }

    /* ------------------------------------------------------------------ */
    /*  Lotes                                                              */
    /* ------------------------------------------------------------------ */

    public static function newBatch($kind, $section, $idLang, $label)
    {
        Db::getInstance()->insert('jt_batch', [
            'date_add' => date('Y-m-d H:i:s'),
            'kind' => pSQL($kind),
            'section' => pSQL(Tools::substr((string) $section, 0, 80)),
            'id_lang' => (int) $idLang,
            'label' => pSQL(Tools::substr((string) $label, 0, 250)),
            'rows' => 0,
            'id_employee' => isset(Context::getContext()->employee->id) ? (int) Context::getContext()->employee->id : 0,
        ]);

        return (int) Db::getInstance()->Insert_ID();
    }

    public static function logRow($idBatch, array $r)
    {
        if (!$idBatch) {
            return;
        }
        $data = [
            'id_batch' => (int) $idBatch,
            'store' => pSQL($r['store']),
            'id_lang' => (int) $r['id_lang'],
            'domain' => pSQL((string) $r['domain']),
            'module' => pSQL((string) $r['module']),
            'iso' => pSQL((string) $r['iso']),
            'lkey' => pSQL((string) $r['lkey'], true),
            'original' => pSQL((string) $r['original'], true),
        ];
        $sql = 'INSERT INTO `' . _DB_PREFIX_ . 'jt_batch_row` (`' . implode('`, `', array_keys($data)) . '`, `theme`, `old_value`, `new_value`) VALUES (\''
            . implode('\', \'', $data) . '\', '
            . ($r['theme'] === null ? 'NULL' : '\'' . pSQL($r['theme']) . '\'') . ', '
            . ($r['old'] === null ? 'NULL' : '\'' . pSQL($r['old'], true) . '\'') . ', '
            . ($r['new'] === null ? 'NULL' : '\'' . pSQL($r['new'], true) . '\'') . ')';
        Db::getInstance()->execute($sql);
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'jt_batch` SET `rows` = `rows` + 1 WHERE `id_batch` = ' . (int) $idBatch);
    }

    public static function batches($limit = 40)
    {
        $out = [];
        foreach ((array) Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'jt_batch` ORDER BY `id_batch` DESC LIMIT ' . (int) $limit) as $b) {
            $l = self::lang($b['id_lang']);
            $out[] = [
                'id' => (int) $b['id_batch'],
                'date' => $b['date_add'],
                'kind' => $b['kind'],
                'section' => self::selName($b['section']),
                'lang' => $l ? $l['iso'] : '',
                'label' => $b['label'],
                'rows' => (int) $b['rows'],
                'undone' => $b['undone_at'] ? $b['undone_at'] : '',
            ];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /*  Guardar                                                            */
    /* ------------------------------------------------------------------ */

    /** fila actual de la tabla translation (o null) */
    public static function dbRow($idLang, $domain, $key, $theme)
    {
        return Db::getInstance()->getRow('SELECT `id_translation`, `translation` FROM `' . _DB_PREFIX_ . 'translation`
            WHERE `id_lang` = ' . (int) $idLang . ' AND `domain` = \'' . pSQL($domain) . '\'
            AND BINARY `key` = BINARY \'' . pSQL($key, true) . '\'
            AND ' . ($theme === null ? '`theme` IS NULL' : '`theme` = \'' . pSQL($theme) . '\'') . '
            ORDER BY `id_translation` DESC');
    }

    /** guarda (o borra, con null o '') una traducción de la tabla translation; @return valor anterior o null */
    public static function setDb($idLang, $domain, $key, $theme, $value)
    {
        $db = Db::getInstance();
        $row = self::dbRow($idLang, $domain, $key, $theme);
        $old = $row ? (string) $row['translation'] : null;
        if ($value === null || $value === '') {
            if ($row) {
                $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'translation` WHERE `id_lang` = ' . (int) $idLang . ' AND `domain` = \'' . pSQL($domain) . '\'
                    AND BINARY `key` = BINARY \'' . pSQL($key, true) . '\' AND ' . ($theme === null ? '`theme` IS NULL' : '`theme` = \'' . pSQL($theme) . '\''));
            }
        } elseif ($row) {
            $db->execute('UPDATE `' . _DB_PREFIX_ . 'translation` SET `translation` = \'' . pSQL($value, true) . '\' WHERE `id_translation` = ' . (int) $row['id_translation']);
        } else {
            $db->execute('INSERT INTO `' . _DB_PREFIX_ . 'translation` (`id_lang`, `key`, `translation`, `domain`, `theme`) VALUES ('
                . (int) $idLang . ', \'' . pSQL($key, true) . '\', \'' . pSQL($value, true) . '\', \'' . pSQL($domain) . '\', '
                . ($theme === null ? 'NULL' : '\'' . pSQL($theme) . '\'') . ')');
        }
        self::forgetDb($idLang);

        return $old;
    }

    /**
     * Guarda varias traducciones de un idioma.
     *
     * @param array $items [uid => valor] (valor '' = quitar la traducción guardada)
     *
     * @return array [guardadas, errores]
     */
    public static function saveMany($idLang, array $items, $idBatch)
    {
        $lang = self::lang($idLang);
        if (!$lang) {
            throw new Exception('Idioma no válido.');
        }
        $c = JtCatalog::get();
        $saved = 0;
        $errors = [];
        $legacy = [];
        foreach ($items as $uid => $value) {
            if (!isset($c['entries'][$uid])) {
                $errors[] = 'Texto no encontrado (' . $uid . '): pulse «Volver a leer los textos».';
                continue;
            }
            $e = $c['entries'][$uid];
            $value = (string) $value;
            if ($e['t'] === 'legacy') {
                $legacy[$e['m']][] = [$e, $value];
                continue;
            }
            $theme = $e['t'] === 'shop' ? self::shopTheme() : null;
            $old = self::setDb($lang['id'], $e['d'], $e['o'], $theme, $value);
            if ($old === $value || ($old === null && $value === '')) {
                continue;
            }
            self::logRow($idBatch, ['store' => 'db', 'id_lang' => $lang['id'], 'domain' => $e['d'], 'theme' => $theme, 'module' => $e['m'], 'iso' => $lang['iso'], 'lkey' => '', 'original' => $e['o'], 'old' => $old, 'new' => $value === '' ? null : $value]);
            ++$saved;
        }
        foreach ($legacy as $module => $list) {
            $changes = [];
            foreach ($list as $pair) {
                $changes[Tools::strtolower($pair[0]['k'])] = $pair[1];
            }
            try {
                $olds = self::writeLegacy($module, $lang['iso'], $changes);
            } catch (Exception $ex) {
                $errors[] = $ex->getMessage();
                continue;
            }
            foreach ($list as $pair) {
                $k = Tools::strtolower($pair[0]['k']);
                $old = isset($olds[$k]) ? $olds[$k] : null;
                $new = $pair[1] === '' ? null : $pair[1];
                if ($old === $new) {
                    continue;
                }
                self::logRow($idBatch, ['store' => 'legacy', 'id_lang' => $lang['id'], 'domain' => '', 'theme' => null, 'module' => $module, 'iso' => $lang['iso'], 'lkey' => $k, 'original' => $pair[0]['o'], 'old' => $old, 'new' => $new]);
                ++$saved;
            }
        }
        if ($saved) {
            self::clearCache();
        }

        return [$saved, $errors];
    }

    /**
     * Cambia claves de modules/<módulo>/translations/<iso>.php (valor null o '' = quitarla).
     *
     * @return array valores anteriores [clave => valor o null]
     */
    public static function writeLegacy($module, $iso, array $changes)
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', $module) || !preg_match('/^[a-z]{2,3}(-[a-z]{2})?$/', $iso)) {
            throw new Exception('Módulo o idioma no válido.');
        }
        $dir = _PS_MODULE_DIR_ . $module . '/translations';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new Exception('No se puede crear la carpeta modules/' . $module . '/translations (permisos).');
        }
        $file = $dir . '/' . $iso . '.php';
        if (is_file($file) && !is_writable($file)) {
            throw new Exception('No se puede escribir modules/' . $module . '/translations/' . $iso . '.php (permisos).');
        }
        if (!is_file($file) && !is_writable($dir)) {
            throw new Exception('No se puede escribir en modules/' . $module . '/translations (permisos).');
        }
        JtCatalog::forgetLegacy($module, $iso);
        $cur = JtCatalog::legacyTranslations($module, $iso);
        // copia del archivo antes del primer cambio del día
        if (is_file($file)) {
            $bk = JtCatalog::cacheDir() . 'backup/';
            if (!is_dir($bk)) {
                @mkdir($bk, 0775, true);
            }
            $bf = $bk . $module . '_' . $iso . '_' . date('Ymd') . '.php';
            if (!is_file($bf)) {
                @copy($file, $bf);
            }
        }
        $olds = [];
        foreach ($changes as $k => $v) {
            $k = Tools::strtolower($k);
            $olds[$k] = isset($cur[$k]) ? $cur[$k] : null;
            if ($v === null || $v === '') {
                unset($cur[$k]);
            } else {
                $cur[$k] = (string) $v;
            }
        }
        if (!$cur) {
            // sin ninguna traducción: el archivo sobra (p. ej. al deshacer lo único que se había puesto)
            if (is_file($file)) {
                @unlink($file);
            }
            JtCatalog::forgetLegacy($module, $iso);

            return $olds;
        }
        $php = "<?php\n\nglobal \$_MODULE;\n\$_MODULE = array();\n";
        foreach ($cur as $k => $v) {
            $php .= '$_MODULE[\'' . str_replace(['\\', "'"], ['\\\\', "\\'"], $k) . '\'] = \'' . str_replace(['\\', "'"], ['\\\\', "\\'"], $v) . "';\n";
        }
        if (@file_put_contents($file, $php) === false) {
            throw new Exception('No se pudo guardar modules/' . $module . '/translations/' . $iso . '.php.');
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        JtCatalog::forgetLegacy($module, $iso);

        return $olds;
    }

    /* ------------------------------------------------------------------ */
    /*  Deshacer                                                           */
    /* ------------------------------------------------------------------ */

    /** @return array notas */
    public static function undo($idBatch)
    {
        $db = Db::getInstance();
        $b = $db->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'jt_batch` WHERE `id_batch` = ' . (int) $idBatch);
        if (!$b) {
            throw new Exception('Lote no encontrado.');
        }
        if ($b['undone_at']) {
            throw new Exception('Este lote ya se deshizo el ' . $b['undone_at'] . '.');
        }
        $rows = (array) $db->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'jt_batch_row` WHERE `id_batch` = ' . (int) $idBatch . ' ORDER BY `id_row` DESC');
        $done = $skipped = 0;
        $legacy = [];
        foreach ($rows as $r) {
            $theme = $r['theme'] === null ? null : (string) $r['theme'];
            if ($r['store'] === 'db') {
                $row = self::dbRow($r['id_lang'], $r['domain'], $r['original'], $theme);
                $now = $row ? (string) $row['translation'] : null;
                if ($now !== ($r['new_value'] === null ? null : (string) $r['new_value'])) {
                    ++$skipped; // se cambió después: no se pisa
                    continue;
                }
                self::setDb($r['id_lang'], $r['domain'], $r['original'], $theme, $r['old_value'] === null ? null : (string) $r['old_value']);
                ++$done;
            } else {
                $legacy[$r['module'] . '|' . $r['iso']][] = $r;
            }
        }
        foreach ($legacy as $mk => $list) {
            list($module, $iso) = explode('|', $mk);
            JtCatalog::forgetLegacy($module, $iso);
            $cur = JtCatalog::legacyTranslations($module, $iso);
            $changes = [];
            foreach ($list as $r) {
                $now = isset($cur[$r['lkey']]) ? $cur[$r['lkey']] : null;
                if ($now !== ($r['new_value'] === null ? null : (string) $r['new_value'])) {
                    ++$skipped;
                    continue;
                }
                $changes[$r['lkey']] = $r['old_value'] === null ? null : (string) $r['old_value'];
                ++$done;
            }
            if ($changes) {
                self::writeLegacy($module, $iso, $changes);
            }
        }
        $db->execute('UPDATE `' . _DB_PREFIX_ . 'jt_batch` SET `undone_at` = \'' . date('Y-m-d H:i:s') . '\' WHERE `id_batch` = ' . (int) $idBatch);
        self::clearCache();
        $notes = ['Deshechos ' . $done . ' cambio(s) del lote n.º ' . (int) $idBatch . '.'];
        if ($skipped) {
            $notes[] = $skipped . ' no se han tocado porque se volvieron a cambiar después del lote.';
        }

        return $notes;
    }

    /* ------------------------------------------------------------------ */
    /*  Tema padre → hijo                                                  */
    /* ------------------------------------------------------------------ */

    public static function parentCount()
    {
        $th = JtCatalog::themes();
        if ($th['parent'] === '') {
            return 0;
        }

        return (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'translation` p WHERE p.`theme` = \'' . pSQL($th['parent']) . '\'
            AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'translation` c WHERE c.`theme` = \'' . pSQL($th['active']) . '\'
            AND c.`id_lang` = p.`id_lang` AND c.`domain` = p.`domain` AND BINARY c.`key` = BINARY p.`key`)');
    }

    /** copia al tema activo las traducciones del tema padre que no tiene; @return notas */
    public static function copyParent()
    {
        $th = JtCatalog::themes();
        if ($th['parent'] === '') {
            throw new Exception('El tema activo (' . $th['active'] . ') no es un tema hijo.');
        }
        $rows = Db::getInstance()->executeS('SELECT p.* FROM `' . _DB_PREFIX_ . 'translation` p WHERE p.`theme` = \'' . pSQL($th['parent']) . '\'
            AND NOT EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'translation` c WHERE c.`theme` = \'' . pSQL($th['active']) . '\'
            AND c.`id_lang` = p.`id_lang` AND c.`domain` = p.`domain` AND BINARY c.`key` = BINARY p.`key`)');
        if (!$rows) {
            return ['El tema ' . $th['active'] . ' ya tiene todas las traducciones de ' . $th['parent'] . '.'];
        }
        $batch = self::newBatch('copy', 'theme', 0, 'Copiar del tema ' . $th['parent'] . ' a ' . $th['active']);
        $n = 0;
        foreach ($rows as $r) {
            $old = self::setDb($r['id_lang'], $r['domain'], $r['key'], $th['active'], (string) $r['translation']);
            $l = self::lang($r['id_lang']);
            self::logRow($batch, ['store' => 'db', 'id_lang' => (int) $r['id_lang'], 'domain' => $r['domain'], 'theme' => $th['active'], 'module' => '', 'iso' => $l ? $l['iso'] : '', 'lkey' => '', 'original' => $r['key'], 'old' => $old, 'new' => (string) $r['translation']]);
            ++$n;
        }
        self::clearCache();

        return ['Copiadas ' . $n . ' traducciones de ' . $th['parent'] . ' a ' . $th['active'] . ' (lote n.º ' . $batch . ', se puede deshacer).'];
    }

    /* ------------------------------------------------------------------ */
    /*  Caché de traducciones de PrestaShop                                */
    /* ------------------------------------------------------------------ */

    public static function clearCache()
    {
        $base = dirname(rtrim(_PS_CACHE_DIR_, '/\\'));
        // PS 1.7/8: var/cache/<entorno>/translations · PS 9: además var/cache/<entorno>/<admin|front|...>/translations
        $dirs = array_merge((array) glob($base . '/*/translations', GLOB_ONLYDIR), (array) glob($base . '/*/*/translations', GLOB_ONLYDIR));
        foreach ($dirs as $dir) {
            self::rrmdir($dir);
        }
        if ((int) Configuration::get('PS_SMARTY_CACHE')) {
            Tools::clearSmartyCache();
        }
    }

    protected static function rrmdir($dir)
    {
        if (!is_dir($dir) || strpos(str_replace('\\', '/', $dir), '/translations') === false) {
            return;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
