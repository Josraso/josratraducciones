<?php
/**
 * Josra Traducciones - traducción automática del catálogo (productos, categorías, características, atributos,
 * fabricantes y páginas CMS) de un idioma de origen (p. ej. español, aunque esté desactivado) a otros.
 *
 * Cómo decide qué traducir, campo a campo (tabla jt_content):
 *  - Nuevo: el destino está vacío o es igual que el origen (lo que deja syncmaster al crear) → se traduce.
 *  - Ya traducido: se guarda la huella del origen y la de lo que se escribió.
 *      · si cambia el origen → se vuelve a traducir;
 *      · si el destino ya no es lo que se escribió (alguien lo retocó a mano) → queda bloqueado y no se toca nunca más;
 *      · si el destino vuelve a ser igual que el origen (otro módulo lo pisó con el español) → se vuelve a traducir.
 *  - Si el destino ya tenía otro texto antes de empezar (escrito a mano en ese idioma) → no se toca.
 *  - URL amigable: se pone una sola vez, con el nombre traducido, y ya no se cambia (posicionamiento).
 * Va por prioridad: primero nombres, después resúmenes y metas, al final las descripciones largas.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JtAuto
{
    /** grupos que se pueden elegir */
    public static $groups = [
        'product' => 'Productos (nombre, resúmenes, descripción, metas, textos de disponibilidad, etiquetas, leyendas de imágenes)',
        'category' => 'Categorías',
        'feature' => 'Características y sus valores',
        'attribute' => 'Atributos y grupos de atributos',
        'manufacturer' => 'Fabricantes (descripciones y metas)',
        'cms' => 'Páginas CMS',
    ];

    /**
     * Campos: entidad => tabla, columna id, si tiene id_shop, grupo, campos [campo => [html, prioridad, url que se genera]]
     */
    protected static $defs = [
        'product' => ['t' => 'product_lang', 'id' => 'id_product', 'shop' => true, 'g' => 'product', 'f' => [
            'name' => [false, 1, 'link_rewrite'],
            'description_short' => [true, 2, ''],
            'meta_title' => [false, 2, ''],
            'meta_description' => [false, 2, ''],
            'available_now' => [false, 2, ''],
            'available_later' => [false, 2, ''],
            'delivery_in_stock' => [false, 2, ''],
            'delivery_out_stock' => [false, 2, ''],
            'description' => [true, 3, ''],
        ]],
        'category' => ['t' => 'category_lang', 'id' => 'id_category', 'shop' => true, 'g' => 'category', 'f' => [
            'name' => [false, 1, 'link_rewrite'],
            'meta_title' => [false, 2, ''],
            'meta_description' => [false, 2, ''],
            'description' => [true, 3, ''],
            'additional_description' => [true, 3, ''],
        ]],
        'feature' => ['t' => 'feature_lang', 'id' => 'id_feature', 'shop' => false, 'g' => 'feature', 'f' => ['name' => [false, 1, '']]],
        'feature_value' => ['t' => 'feature_value_lang', 'id' => 'id_feature_value', 'shop' => false, 'g' => 'feature', 'f' => ['value' => [false, 1, '']]],
        'attribute_group' => ['t' => 'attribute_group_lang', 'id' => 'id_attribute_group', 'shop' => false, 'g' => 'attribute', 'f' => ['name' => [false, 1, ''], 'public_name' => [false, 1, '']]],
        'attribute' => ['t' => 'attribute_lang', 'id' => 'id_attribute', 'shop' => false, 'g' => 'attribute', 'f' => ['name' => [false, 1, '']]],
        'image' => ['t' => 'image_lang', 'id' => 'id_image', 'shop' => false, 'g' => 'product', 'f' => ['legend' => [false, 2, '']]],
        'manufacturer' => ['t' => 'manufacturer_lang', 'id' => 'id_manufacturer', 'shop' => false, 'g' => 'manufacturer', 'f' => [
            'meta_title' => [false, 2, ''],
            'meta_description' => [false, 2, ''],
            'short_description' => [true, 3, ''],
            'description' => [true, 3, ''],
        ]],
        'cms' => ['t' => 'cms_lang', 'id' => 'id_cms', 'shop' => true, 'g' => 'cms', 'f' => [
            'meta_title' => [false, 1, 'link_rewrite'],
            'head_seo_title' => [false, 2, ''],
            'meta_description' => [false, 2, ''],
            'content' => [true, 3, ''],
        ]],
    ];

    protected static $cols = null;

    /* ------------------------------------------------------------------ */
    /*  Configuración                                                      */
    /* ------------------------------------------------------------------ */

    public static function enabled()
    {
        return (int) Configuration::get('JT_AUTO_ON') === 1;
    }

    public static function sourceLang()
    {
        return JtStore::lang((int) Configuration::get('JT_AUTO_SRC'));
    }

    /** idiomas de destino (sin el de origen) */
    public static function targets()
    {
        $src = (int) Configuration::get('JT_AUTO_SRC');
        $ids = array_filter(array_map('intval', explode(',', (string) Configuration::get('JT_AUTO_TARGETS'))));
        $out = [];
        foreach ($ids as $id) {
            $l = JtStore::lang($id);
            if ($l && $id !== $src) {
                $out[$id] = $l;
            }
        }

        return $out;
    }

    public static function groupsOn()
    {
        $g = array_filter(explode(',', (string) Configuration::get('JT_AUTO_GROUPS')));

        return $g ? $g : array_keys(self::$groups);
    }

    public static function cronToken()
    {
        $t = (string) Configuration::get('JT_AUTO_TOKEN');
        if ($t === '') {
            $t = Tools::passwdGen(24);
            Configuration::updateValue('JT_AUTO_TOKEN', $t);
        }

        return $t;
    }

    public static function cronUrl()
    {
        return Context::getContext()->link->getModuleLink('josratraducciones', 'cron', ['token' => self::cronToken()], true);
    }

    /** columnas que existen en esta versión: [tabla][columna] = longitud máxima (0 = texto largo) */
    protected static function cols()
    {
        if (self::$cols === null) {
            self::$cols = [];
            $rows = Db::getInstance()->executeS('SELECT `TABLE_NAME` t, `COLUMN_NAME` c, `CHARACTER_MAXIMUM_LENGTH` l, `DATA_TYPE` d FROM `information_schema`.`COLUMNS`
                WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` LIKE \'' . pSQL(str_replace('_', '\\_', _DB_PREFIX_)) . '%\\_lang\'');
            foreach ((array) $rows as $r) {
                $t = substr($r['t'], strlen(_DB_PREFIX_));
                self::$cols[$t][$r['c']] = in_array($r['d'], ['varchar', 'char'], true) ? (int) $r['l'] : 0;
            }
        }

        return self::$cols;
    }

    /** lista de [entidad, campo, html, prioridad, url] de lo elegido, ordenada por prioridad */
    protected static function fields()
    {
        $cols = self::cols();
        $on = self::groupsOn();
        $out = [];
        foreach (self::$defs as $ent => $d) {
            if (!in_array($d['g'], $on, true) || !isset($cols[$d['t']])) {
                continue;
            }
            foreach ($d['f'] as $f => $x) {
                if (isset($cols[$d['t']][$f])) {
                    $out[] = ['e' => $ent, 'f' => $f, 'html' => $x[0], 'p' => $x[1], 'url' => $x[2] !== '' && isset($cols[$d['t']][$x[2]]) ? $x[2] : ''];
                }
            }
        }
        usort($out, function ($a, $b) { return $a['p'] - $b['p']; });

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /*  Detección                                                          */
    /* ------------------------------------------------------------------ */

    protected static function fromSql($ent, $field, $src, $tgt)
    {
        $d = self::$defs[$ent];
        $p = _DB_PREFIX_;
        $sid = $d['shop'] ? 's.`id_shop`' : '0';

        return ' FROM `' . $p . $d['t'] . '` s
            INNER JOIN `' . $p . $d['t'] . '` t ON t.`' . $d['id'] . '` = s.`' . $d['id'] . '` AND t.`id_lang` = ' . (int) $tgt . ($d['shop'] ? ' AND t.`id_shop` = s.`id_shop`' : '') . '
            LEFT JOIN `' . $p . 'jt_content` c ON c.`entity` = \'' . pSQL($ent) . '\' AND c.`id` = s.`' . $d['id'] . '` AND c.`id_shop` = ' . $sid . '
                AND c.`field` = \'' . pSQL($field) . '\' AND c.`id_lang` = ' . (int) $tgt . '
            WHERE s.`id_lang` = ' . (int) $src . ' AND s.`' . $field . '` IS NOT NULL AND s.`' . $field . '` <> \'\'';
    }

    /** condición de «hay que traducirlo» (después de marcar los retocados a mano) */
    protected static function pendingSql($field)
    {
        $s = 's.`' . $field . '`';
        $t = 't.`' . $field . '`';

        return ' AND ((c.`id` IS NULL AND (' . $t . ' IS NULL OR ' . $t . ' = \'\' OR BINARY ' . $t . ' = BINARY ' . $s . '))
            OR (c.`manual` = 0 AND (c.`src_hash` <> MD5(' . $s . ') OR c.`out_hash` <> MD5(IFNULL(' . $t . ', \'\')))))';
    }

    /** lo que se retocó a mano después de traducirlo queda bloqueado */
    protected static function markManual($ent, $field, $src, $tgt)
    {
        $d = self::$defs[$ent];
        $p = _DB_PREFIX_;
        Db::getInstance()->execute('UPDATE `' . $p . 'jt_content` c
            INNER JOIN `' . $p . $d['t'] . '` t ON t.`' . $d['id'] . '` = c.`id` AND t.`id_lang` = c.`id_lang`' . ($d['shop'] ? ' AND t.`id_shop` = c.`id_shop`' : '') . '
            INNER JOIN `' . $p . $d['t'] . '` s ON s.`' . $d['id'] . '` = c.`id` AND s.`id_lang` = ' . (int) $src . ($d['shop'] ? ' AND s.`id_shop` = c.`id_shop`' : '') . '
            SET c.`manual` = 1, c.`date_upd` = NOW()
            WHERE c.`entity` = \'' . pSQL($ent) . '\' AND c.`field` = \'' . pSQL($field) . '\' AND c.`id_lang` = ' . (int) $tgt . '
              AND c.`manual` = 0 AND c.`out_hash` <> \'\' AND c.`out_hash` <> MD5(IFNULL(t.`' . $field . '`, \'\'))
              AND NOT (BINARY IFNULL(t.`' . $field . '`, \'\') = BINARY IFNULL(s.`' . $field . '`, \'\'))');
    }

    protected static function record($ent, $id, $idShop, $field, $idLang, $srcHash, $outHash, $manual)
    {
        Db::getInstance()->execute('REPLACE INTO `' . _DB_PREFIX_ . 'jt_content` (`entity`, `id`, `id_shop`, `field`, `id_lang`, `src_hash`, `out_hash`, `manual`, `date_upd`)
            VALUES (\'' . pSQL($ent) . '\', ' . (int) $id . ', ' . (int) $idShop . ', \'' . pSQL($field) . '\', ' . (int) $idLang . ', \'' . pSQL($srcHash) . '\', \'' . pSQL($outHash) . '\', ' . (int) $manual . ', NOW())');
    }

    /* ------------------------------------------------------------------ */
    /*  Estado (para la pantalla)                                          */
    /* ------------------------------------------------------------------ */

    public static function status()
    {
        $src = self::sourceLang();
        $out = ['ok' => (bool) $src, 'targets' => [], 'month' => self::monthUsed(), 'paused' => self::pausedUntil(), 'last' => json_decode((string) Configuration::get('JT_AUTO_LAST'), true)];
        if (!$src) {
            return $out;
        }
        $db = Db::getInstance();
        foreach (self::targets() as $idT => $lt) {
            $pend = 0;
            $chars = 0;
            $byGroup = [];
            foreach (self::fields() as $f) {
                self::markManual($f['e'], $f['f'], $src['id'], $idT);
                $r = $db->getRow('SELECT COUNT(*) n, SUM(CHAR_LENGTH(s.`' . $f['f'] . '`)) c' . self::fromSql($f['e'], $f['f'], $src['id'], $idT) . self::pendingSql($f['f']));
                $pend += (int) $r['n'];
                $chars += (int) $r['c'];
                $g = self::$defs[$f['e']]['g'];
                $byGroup[$g] = (isset($byGroup[$g]) ? $byGroup[$g] : 0) + (int) $r['n'];
            }
            $tags = in_array('product', self::groupsOn(), true) ? self::pendingTags($src['id'], $idT, 0, true) : ['n' => 0, 'c' => 0];
            $pend += $tags['n'];
            $chars += $tags['c'];
            $done = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'jt_content` WHERE `id_lang` = ' . (int) $idT . ' AND `manual` = 0');
            $manual = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'jt_content` WHERE `id_lang` = ' . (int) $idT . ' AND `manual` = 1 AND `field` NOT IN (\'link_rewrite\', \'tags\')');
            $out['targets'][] = ['id' => $idT, 'name' => $lt['name'], 'iso' => $lt['iso'], 'pending' => $pend, 'chars' => $chars, 'groups' => $byGroup, 'done' => $done, 'manual' => $manual, 'deepl' => JtDeepl::targetFor($lt['iso'])];
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /*  Cupo                                                               */
    /* ------------------------------------------------------------------ */

    public static function monthUsed()
    {
        return Configuration::get('JT_AUTO_MONTH') === date('Y-m') ? (int) Configuration::get('JT_AUTO_CHARS') : 0;
    }

    protected static function addUsed($n)
    {
        if (Configuration::get('JT_AUTO_MONTH') !== date('Y-m')) {
            Configuration::updateValue('JT_AUTO_MONTH', date('Y-m'));
            Configuration::updateValue('JT_AUTO_CHARS', 0);
        }
        Configuration::updateValue('JT_AUTO_CHARS', (int) Configuration::get('JT_AUTO_CHARS') + (int) $n);
    }

    public static function pausedUntil()
    {
        $p = (string) Configuration::get('JT_AUTO_PAUSE');

        return $p !== '' && $p > date('Y-m-d H:i:s') ? $p : '';
    }

    /* ------------------------------------------------------------------ */
    /*  Traducir                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Una pasada: traduce lo pendiente por prioridad hasta gastar $budget caracteres o $seconds segundos.
     *
     * @param bool $manualRun lanzado desde el botón (se hace aunque esté desactivado el automático)
     *
     * @return array resumen: translated, chars, pending_left, notes[], stop (motivo si se paró)
     */
    public static function run($manualRun = false, $budget = 0, $seconds = 50)
    {
        $res = ['translated' => 0, 'chars' => 0, 'notes' => [], 'stop' => '', 'more' => false];
        if (!$manualRun && !self::enabled()) {
            $res['stop'] = 'La traducción automática está desactivada.';

            return $res;
        }
        if (self::pausedUntil()) {
            $res['stop'] = 'DeepL no tiene cupo este mes: se sigue el ' . Tools::substr(self::pausedUntil(), 0, 10) . '.';

            return $res;
        }
        $src = self::sourceLang();
        $targets = self::targets();
        if (!$src || !$targets) {
            $res['stop'] = 'Falta elegir el idioma de origen y los de destino (configuración de la traducción automática).';

            return $res;
        }
        $deepl = JtDeepl::fromConfig();
        if (!$deepl->hasKey()) {
            $res['stop'] = 'Falta la clave de DeepL.';

            return $res;
        }
        $db = Db::getInstance();
        $lock = (int) $db->getValue('SELECT GET_LOCK(\'' . pSQL(_DB_NAME_ . '_jt_auto') . '\', 0)');
        if (!$lock) {
            $res['stop'] = 'Ya hay otra pasada en marcha.';

            return $res;
        }
        @set_time_limit($seconds + 60);
        $start = time();
        $budget = $budget > 0 ? $budget : max(1000, (int) Configuration::get('JT_AUTO_RUN_CHARS'));
        $monthMax = (int) Configuration::get('JT_AUTO_MONTH_MAX');
        if ($monthMax > 0) {
            $left = $monthMax - self::monthUsed();
            if ($left <= 0) {
                $db->execute('SELECT RELEASE_LOCK(\'' . pSQL(_DB_NAME_ . '_jt_auto') . '\')');
                $res['stop'] = 'Se ha llegado al máximo de caracteres que puso para este mes (' . $monthMax . ').';

                return $res;
            }
            $budget = min($budget, $left);
        }
        $srcIso = $src['iso'];
        $touchedProducts = [];
        try {
            foreach ($targets as $idT => $lt) {
                if (JtDeepl::targetFor($lt['iso']) === '') {
                    $res['notes'][] = 'DeepL no traduce al idioma «' . $lt['iso'] . '»: póngale su código en la configuración.';
                    continue;
                }
                foreach (self::fields() as $f) {
                    while (true) {
                        if ($res['chars'] >= $budget || time() - $start > $seconds) {
                            $res['more'] = true;
                            break 3;
                        }
                        self::markManual($f['e'], $f['f'], $src['id'], $idT);
                        $n = self::doField($deepl, $f, $src, $lt, $budget - $res['chars'], $res, $touchedProducts);
                        if ($n === 0) {
                            break;
                        }
                    }
                }
                if (in_array('product', self::groupsOn(), true)) {
                    self::doTags($deepl, $src, $lt, $budget - $res['chars'], $res, $touchedProducts);
                }
            }
        } catch (Exception $e) {
            if ($deepl->lastCode === 456) {
                Configuration::updateValue('JT_AUTO_PAUSE', date('Y-m-01 00:00:00', strtotime('first day of next month')));
            }
            $res['stop'] = $e->getMessage();
        }
        if ($res['chars']) {
            self::addUsed($res['chars']);
        }
        // que el buscador de la tienda encuentre los productos por el nombre nuevo
        foreach (array_slice(array_keys($touchedProducts), 0, 300) as $idp) {
            try {
                Search::indexation(false, (int) $idp);
            } catch (Exception $e) {
                // el buscador se reindexa igualmente desde Preferencias > Buscar
            }
        }
        $db->execute('SELECT RELEASE_LOCK(\'' . pSQL(_DB_NAME_ . '_jt_auto') . '\')');
        Configuration::updateValue('JT_AUTO_LAST', json_encode(['date' => date('Y-m-d H:i:s'), 'translated' => $res['translated'], 'chars' => $res['chars'], 'stop' => $res['stop']]));

        return $res;
    }

    /** traduce un bloque de un campo; @return int textos tratados (0 = no queda nada) */
    protected static function doField(JtDeepl $deepl, array $f, array $src, array $lt, $budget, array &$res, array &$touched)
    {
        $d = self::$defs[$f['e']];
        $db = Db::getInstance();
        $field = $f['f'];
        $sid = $d['shop'] ? 's.`id_shop`' : '0';
        $rows = $db->executeS('SELECT s.`' . $d['id'] . '` AS id, ' . $sid . ' AS id_shop, s.`' . $field . '` AS src, t.`' . $field . '` AS cur'
            . ($f['url'] !== '' ? ', s.`' . $f['url'] . '` AS src_url, t.`' . $f['url'] . '` AS cur_url' : '')
            . self::fromSql($f['e'], $field, $src['id'], $lt['id']) . self::pendingSql($field)
            . ' ORDER BY s.`' . $d['id'] . '` LIMIT ' . ($f['html'] ? 20 : 100));
        if (!$rows) {
            return 0;
        }
        $texts = [];
        foreach ($rows as $k => $r) {
            $texts[$k] = (string) $r['src'];
        }
        list($done, $errors, $sent) = $deepl->translateContent($texts, $lt['iso'], $src['iso'], $f['html'], $budget);
        $res['chars'] += $sent;
        $cols = self::cols();
        $max = isset($cols[$d['t']][$field]) ? $cols[$d['t']][$field] : 0;
        $where = function ($r) use ($d, $lt) {
            return '`' . $d['id'] . '` = ' . (int) $r['id'] . ' AND `id_lang` = ' . (int) $lt['id'] . ($d['shop'] ? ' AND `id_shop` = ' . (int) $r['id_shop'] : '');
        };
        $handled = 0;
        foreach ($rows as $k => $r) {
            if (isset($errors[$k])) {
                $res['notes'][] = $f['e'] . ' #' . $r['id'] . ' (' . $field . '): ' . $errors[$k];
                // no se reintenta en cada pasada: se apunta como hecho con el texto actual
                self::record($f['e'], $r['id'], $r['id_shop'], $field, $lt['id'], md5((string) $r['src']), md5((string) $r['cur']), 0);
                ++$handled;
                continue;
            }
            if (!isset($done[$k])) {
                continue; // no cupo en esta pasada
            }
            $v = (string) $done[$k];
            if (!$f['html']) {
                $v = trim(preg_replace('/\s+/u', ' ', $v));
                if ($field === 'name' || $field === 'value' || $field === 'public_name' || $field === 'legend') {
                    $v = str_replace(['<', '>', ';', '=', '#', '{', '}'], ' ', $v);
                    $v = trim(preg_replace('/\s+/u', ' ', $v));
                }
                if ($max > 0 && Tools::strlen($v) > $max) {
                    $v = rtrim(Tools::substr($v, 0, $max));
                }
            }
            if ($v === '') {
                $v = (string) $r['src'];
            }
            $set = '`' . $field . '` = \'' . pSQL($v, true) . '\'';
            // URL amigable: solo la primera vez, con el nombre traducido; después ya no se cambia
            if ($f['url'] !== '') {
                $locked = $db->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'jt_content` WHERE `entity` = \'' . pSQL($f['e']) . '\' AND `id` = ' . (int) $r['id'] . ' AND `id_shop` = ' . (int) $r['id_shop'] . ' AND `field` = \'' . pSQL($f['url']) . '\' AND `id_lang` = ' . (int) $lt['id']);
                if (!$locked) {
                    $curUrl = (string) $r['cur_url'];
                    if ($curUrl === '' || $curUrl === (string) $r['src_url']) {
                        $slug = trim((string) Tools::str2url($v), '-');
                        if ($slug !== '' && $slug !== '-') {
                            $set .= ', `' . $f['url'] . '` = \'' . pSQL(Tools::substr($slug, 0, 128)) . '\'';
                        }
                    }
                    self::record($f['e'], $r['id'], $r['id_shop'], $f['url'], $lt['id'], '', '', 1);
                }
            }
            $db->execute('UPDATE `' . _DB_PREFIX_ . $d['t'] . '` SET ' . $set . ' WHERE ' . $where($r));
            self::record($f['e'], $r['id'], $r['id_shop'], $field, $lt['id'], md5((string) $r['src']), md5($v), 0);
            ++$res['translated'];
            ++$handled;
            if ($f['e'] === 'product') {
                $touched[(int) $r['id']] = true;
            }
        }

        return $handled;
    }

    /** productos con etiquetas en el idioma de origen y ninguna en el de destino */
    protected static function pendingTags($srcId, $tgtId, $limit, $count = false)
    {
        $p = _DB_PREFIX_;
        $sql = ' FROM `' . $p . 'product_tag` ps INNER JOIN `' . $p . 'tag` tg ON tg.`id_tag` = ps.`id_tag`
            WHERE ps.`id_lang` = ' . (int) $srcId . '
              AND NOT EXISTS (SELECT 1 FROM `' . $p . 'product_tag` pt WHERE pt.`id_product` = ps.`id_product` AND pt.`id_lang` = ' . (int) $tgtId . ')
              AND NOT EXISTS (SELECT 1 FROM `' . $p . 'jt_content` c WHERE c.`entity` = \'product\' AND c.`id` = ps.`id_product` AND c.`field` = \'tags\' AND c.`id_lang` = ' . (int) $tgtId . ')';
        if ($count) {
            $r = Db::getInstance()->getRow('SELECT COUNT(DISTINCT ps.`id_product`) n, SUM(CHAR_LENGTH(tg.`name`) + 1) c' . $sql);

            return ['n' => (int) $r['n'], 'c' => (int) $r['c']];
        }
        $rows = Db::getInstance()->executeS('SELECT ps.`id_product`, GROUP_CONCAT(tg.`name` SEPARATOR \'|\') tags' . $sql . ' GROUP BY ps.`id_product` LIMIT ' . (int) $limit);
        $out = [];
        foreach ((array) $rows as $r) {
            $out[(int) $r['id_product']] = $r['tags'];
        }

        return $out;
    }

    protected static function doTags(JtDeepl $deepl, array $src, array $lt, $budget, array &$res, array &$touched)
    {
        if ($budget <= 0) {
            return;
        }
        $list = self::pendingTags($src['id'], $lt['id'], 100);
        if (!$list) {
            return;
        }
        $texts = [];
        foreach ($list as $idp => $tags) {
            $texts[$idp] = str_replace('|', ', ', $tags);
        }
        list($done, $errors, $sent) = $deepl->translateContent($texts, $lt['iso'], $src['iso'], false, $budget);
        $res['chars'] += $sent;
        foreach ($list as $idp => $unused) {
            if (!isset($done[$idp]) && !isset($errors[$idp])) {
                continue;
            }
            if (isset($done[$idp])) {
                $tags = [];
                foreach (explode(',', $done[$idp]) as $t) {
                    $t = trim(str_replace(['<', '>', ';', '=', '#', '{', '}'], ' ', $t));
                    if ($t !== '') {
                        $tags[] = Tools::substr($t, 0, 32);
                    }
                }
                if ($tags) {
                    try {
                        Tag::addTags((int) $lt['id'], (int) $idp, $tags);
                    } catch (Exception $e) {
                        $res['notes'][] = 'Etiquetas del producto #' . $idp . ': ' . $e->getMessage();
                    }
                }
                ++$res['translated'];
                $touched[$idp] = true;
            }
            self::record('product', $idp, 0, 'tags', $lt['id'], '', '', 1);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Retocados a mano                                                   */
    /* ------------------------------------------------------------------ */

    public static $fieldNames = [
        'name' => 'nombre', 'description_short' => 'resumen', 'description' => 'descripción', 'meta_title' => 'meta título',
        'meta_description' => 'meta descripción', 'available_now' => 'texto en stock', 'available_later' => 'texto sin stock',
        'delivery_in_stock' => 'plazo en stock', 'delivery_out_stock' => 'plazo sin stock', 'additional_description' => 'descripción adicional',
        'value' => 'valor', 'public_name' => 'nombre público', 'legend' => 'leyenda', 'short_description' => 'resumen',
        'head_seo_title' => 'título SEO', 'content' => 'contenido',
    ];

    public static $entityNames = [
        'product' => 'Producto', 'category' => 'Categoría', 'feature' => 'Característica', 'feature_value' => 'Valor de característica',
        'attribute_group' => 'Grupo de atributos', 'attribute' => 'Atributo', 'image' => 'Imagen', 'manufacturer' => 'Fabricante', 'cms' => 'Página CMS',
    ];

    public static function manualList($idLang, $limit = 300)
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'jt_content` WHERE `id_lang` = ' . (int) $idLang . ' AND `manual` = 1
            AND `field` NOT IN (\'link_rewrite\', \'tags\') ORDER BY `date_upd` DESC LIMIT ' . (int) $limit);
        $out = [];
        $nameCol = ['product' => 'name', 'category' => 'name', 'feature' => 'name', 'feature_value' => 'value', 'attribute_group' => 'name', 'attribute' => 'name', 'image' => 'legend', 'manufacturer' => '', 'cms' => 'meta_title'];
        foreach ((array) $rows as $r) {
            $label = '';
            if (isset(self::$defs[$r['entity']])) {
                $d = self::$defs[$r['entity']];
                if ($r['entity'] === 'manufacturer') {
                    $label = (string) Db::getInstance()->getValue('SELECT `name` FROM `' . _DB_PREFIX_ . 'manufacturer` WHERE `id_manufacturer` = ' . (int) $r['id']);
                } elseif ($nameCol[$r['entity']] !== '') {
                    $label = (string) Db::getInstance()->getValue('SELECT `' . $nameCol[$r['entity']] . '` FROM `' . _DB_PREFIX_ . $d['t'] . '` WHERE `' . $d['id'] . '` = ' . (int) $r['id'] . ' AND `id_lang` = ' . (int) $idLang . ($d['shop'] ? ' AND `id_shop` = ' . (int) $r['id_shop'] : ''));
                }
            }
            $out[] = [
                'key' => $r['entity'] . '|' . $r['id'] . '|' . $r['id_shop'] . '|' . $r['field'],
                'what' => (isset(self::$entityNames[$r['entity']]) ? self::$entityNames[$r['entity']] : $r['entity']) . ' #' . $r['id'],
                'label' => $label,
                'field' => isset(self::$fieldNames[$r['field']]) ? self::$fieldNames[$r['field']] : $r['field'],
                'date' => $r['date_upd'],
            ];
        }

        return $out;
    }

    /** vuelve a dejar que se traduzca automáticamente (se traduce en la próxima pasada) */
    public static function unlock($idLang, $key)
    {
        $p = explode('|', (string) $key);
        if (count($p) !== 4 || !isset(self::$defs[$p[0]])) {
            throw new Exception('Elemento no válido.');
        }
        Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'jt_content` SET `manual` = 0, `out_hash` = \'\', `date_upd` = NOW()
            WHERE `entity` = \'' . pSQL($p[0]) . '\' AND `id` = ' . (int) $p[1] . ' AND `id_shop` = ' . (int) $p[2] . '
            AND `field` = \'' . pSQL($p[3]) . '\' AND `id_lang` = ' . (int) $idLang);
    }
}
