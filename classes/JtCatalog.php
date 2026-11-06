<?php
/**
 * Josra Traducciones - catálogo de textos de la tienda.
 *
 * Reúne todos los textos traducibles, separados por apartado:
 *   shop    tienda: dominios Shop.* de PrestaShop y los propios del tema activo y su padre
 *   module  módulos con el sistema nuevo (dominios Modules.*)
 *   legacy  módulos con el sistema antiguo ($this->l() / {l mod=}), en modules/<módulo>/translations/<iso>.php
 *   admin   back-office (dominios Admin.*)
 *   mail    correos (Emails.Subject y Emails.Body)
 *
 * Los textos originales salen de los catálogos de PrestaShop (translations/default o app/Resources/translations/default
 * y los paquetes de idioma instalados) y de leer las plantillas y el código del tema y de los módulos.
 * Se guarda en caché (var/cache/.../josratraducciones) y se vuelve a leer con «Volver a leer los textos».
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JtCatalog
{
    const CACHE_VERSION = 4;

    /** @var array|null */
    protected static $catalog = null;

    protected static $packs = [];

    protected static $legacyFiles = [];

    /* ------------------------------------------------------------------ */
    /*  Rutas                                                              */
    /* ------------------------------------------------------------------ */

    /** carpeta de catálogos del núcleo: translations (PS 9) o app/Resources/translations (1.7 y 8) */
    public static function coreDir()
    {
        foreach ([_PS_ROOT_DIR_ . '/translations', _PS_ROOT_DIR_ . '/app/Resources/translations'] as $d) {
            if (is_dir($d . '/default') || glob($d . '/*-*', GLOB_ONLYDIR)) {
                return $d;
            }
        }

        return _PS_ROOT_DIR_ . '/translations';
    }

    public static function cacheDir()
    {
        $d = rtrim(_PS_CACHE_DIR_, '/\\') . '/josratraducciones/';
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
        }

        return $d;
    }

    /** tema activo y su padre */
    public static function themes()
    {
        $active = '';
        $ctx = Context::getContext();
        if (isset($ctx->shop) && isset($ctx->shop->theme) && is_object($ctx->shop->theme) && method_exists($ctx->shop->theme, 'getName')) {
            $active = (string) $ctx->shop->theme->getName();
        }
        if ($active === '' && isset($ctx->shop->theme_name)) {
            $active = (string) $ctx->shop->theme_name;
        }
        if ($active === '' && defined('_THEME_NAME_')) {
            $active = _THEME_NAME_;
        }
        $parent = '';
        $yml = _PS_ALL_THEMES_DIR_ . $active . '/config/theme.yml';
        if (is_file($yml) && preg_match('/^parent:\s*([\w.-]+)/m', (string) file_get_contents($yml), $m)) {
            $parent = $m[1];
        }

        return ['active' => $active, 'parent' => $parent];
    }

    /* ------------------------------------------------------------------ */
    /*  Dominios                                                           */
    /* ------------------------------------------------------------------ */

    /** «Shop.Theme.Actions» → «ShopThemeActions» (como lo guarda PrestaShop en la base de datos) */
    public static function dotless($domain)
    {
        return str_replace('.', '', (string) $domain);
    }

    /** «ShopThemeActions» → «Shop.Theme.Actions» */
    public static function dotted($domain)
    {
        $domain = (string) $domain;
        if (strpos($domain, '.') !== false) {
            return $domain;
        }

        return trim(preg_replace('/(?<!^)([A-Z])/', '.$1', $domain), '.');
    }

    /** apartado de un dominio */
    public static function sectionOf($domain)
    {
        $d = self::dotless($domain);
        if (strpos($d, 'Admin') === 0) {
            return 'admin';
        }
        if (strpos($d, 'Modules') === 0) {
            return 'module';
        }
        if (strpos($d, 'Emails') === 0) {
            return 'mail';
        }
        if (strpos($d, 'Install') === 0 || $d === 'messages' || $d === 'Messages') {
            return '';
        }

        return 'shop';
    }

    protected static $moduleMap = null;

    /** dominios de módulos de PrestaShop que no siguen la regla del nombre */
    protected static $domainAlias = ['modulesganalytics' => 'ps_googleanalytics', 'modulesthemecusto' => 'ps_themecusto'];

    /**
     * Módulo de un dominio: «ModulesEmailalertsShop» o «Modules.Emailalerts.Shop» → «ps_emailalerts».
     * PrestaShop forma el dominio con el nombre del módulo sin «ps_» ni «_» (y algunos dejan el «Ps»): se compara
     * con todos los módulos instalados y gana el nombre más largo que encaje.
     */
    public static function moduleOfDomain($domain)
    {
        $d = Tools::strtolower(self::dotless($domain));
        if (self::$moduleMap === null) {
            self::$moduleMap = [];
            foreach (self::installedModules() as $n) {
                $plain = Tools::strtolower(str_replace('_', '', $n));
                self::$moduleMap['modules' . $plain] = $n;
                $noPs = Tools::strtolower(str_replace('_', '', preg_replace('/^ps_/', '', $n)));
                if (!isset(self::$moduleMap['modules' . $noPs])) {
                    self::$moduleMap['modules' . $noPs] = $n;
                }
            }
            foreach (self::$domainAlias as $k => $n) {
                self::$moduleMap[$k] = $n;
            }
            uksort(self::$moduleMap, function ($a, $b) { return strlen($b) - strlen($a); });
        }
        foreach (self::$moduleMap as $prefix => $n) {
            if (strpos($d, $prefix) === 0) {
                return $n;
            }
        }
        // módulo no instalado: la palabra que va tras «Modules»
        $parts = explode('.', self::dotted($domain));

        return isset($parts[1]) ? Tools::strtolower($parts[1]) : '';
    }

    /** nombre visible de un módulo (de su config.xml) */
    public static function moduleLabel($name)
    {
        $iso = isset(Context::getContext()->language->iso_code) ? Context::getContext()->language->iso_code : 'en';
        foreach ([_PS_MODULE_DIR_ . $name . '/config_' . $iso . '.xml', _PS_MODULE_DIR_ . $name . '/config.xml'] as $f) {
            if (is_file($f) && preg_match('/<displayName>\s*(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?\s*<\/displayName>/s', (string) @file_get_contents($f), $m) && trim($m[1]) !== '') {
                return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'));
            }
        }

        return $name;
    }

    /* ------------------------------------------------------------------ */
    /*  Catálogo                                                           */
    /* ------------------------------------------------------------------ */

    public static function uid($type, $domain, $module, $source, $original)
    {
        return substr(md5($type . '|' . $domain . '|' . $module . '|' . $source . '|' . $original), 0, 16);
    }

    /**
     * @return array ['built' => fecha, 'themes' => [...], 'entries' => [uid => entrada], 'legacy_lang' => [módulo => iso del original]]
     *               entrada: t (apartado), d (dominio sin puntos; módulo en legacy), m (módulo), s (archivo, legacy), o (original), k (clave, legacy)
     */
    public static function get($rebuild = false)
    {
        if (self::$catalog !== null && !$rebuild) {
            return self::$catalog;
        }
        $file = self::cacheDir() . 'catalog.json';
        if (!$rebuild && is_file($file)) {
            $c = json_decode((string) file_get_contents($file), true);
            $th = self::themes();
            if (is_array($c) && isset($c['v']) && (int) $c['v'] === self::CACHE_VERSION && isset($c['themes']['active']) && $c['themes']['active'] === $th['active']) {
                return self::$catalog = $c;
            }
        }
        $c = self::build();
        @file_put_contents($file, json_encode($c));

        return self::$catalog = $c;
    }

    protected static function add(array &$entries, $type, $domain, $module, $source, $original, $key = '', $from = '')
    {
        $original = (string) $original;
        if ($original === '' || Tools::strlen($original) > 5000) {
            return;
        }
        $uid = self::uid($type, $domain, $module, $source, $original);
        if (!isset($entries[$uid])) {
            $entries[$uid] = ['t' => $type, 'd' => $domain, 'm' => $module, 's' => $source, 'o' => $original, 'k' => $key, 'f' => $from];
        }
    }

    protected static function build()
    {
        @set_time_limit(300);
        $entries = [];
        $th = self::themes();

        // 1. catálogos de PrestaShop: textos originales de «default» y de los paquetes de idioma instalados
        $core = self::coreDir();
        $dirs = [];
        if (is_dir($core . '/default')) {
            $dirs[] = $core . '/default';
        }
        foreach ((array) glob($core . '/*-*', GLOB_ONLYDIR) as $d) {
            $dirs[] = $d;
        }
        foreach ($dirs as $dir) {
            foreach (self::xlfFiles($dir) as $f) {
                $domain = self::domainFromXlf($f);
                $sec = self::sectionOf($domain);
                if ($sec === '') {
                    continue;
                }
                $mod = $sec === 'module' ? self::moduleOfDomain($domain) : '';
                foreach (self::readXlf($f) as $src => $unused) {
                    self::add($entries, $sec, self::dotless($domain), $mod, '', $src, '', 'core');
                }
            }
        }

        // 2. plantillas del tema activo y su padre
        foreach (array_filter([$th['active'], $th['parent']]) as $theme) {
            $tdir = _PS_ALL_THEMES_DIR_ . $theme;
            if (!is_dir($tdir)) {
                continue;
            }
            foreach (self::files($tdir, ['tpl']) as $f) {
                $isModuleOverride = strpos(str_replace('\\', '/', $f), '/' . $theme . '/modules/') !== false;
                foreach (self::extractTpl((string) @file_get_contents($f)) as $hit) {
                    if ($hit['d'] !== '') {
                        $sec = self::sectionOf($hit['d']);
                        if ($sec === '' || $sec === 'mail') {
                            continue;
                        }
                        $mod = $sec === 'module' ? self::moduleOfDomain($hit['d']) : '';
                        self::add($entries, $sec, self::dotless($hit['d']), $mod, '', $hit['s'], '', 'theme');
                    } elseif ($hit['mod'] !== '' && $isModuleOverride) {
                        $src = Tools::strtolower(basename($f, '.tpl'));
                        self::add($entries, 'legacy', $hit['mod'], $hit['mod'], $src, $hit['s'], self::legacyKey($hit['mod'], $src, $hit['s']), 'theme');
                    }
                }
            }
        }

        // 3. módulos instalados: sistema nuevo (Modules.*) y antiguo ($this->l / {l mod=})
        $legacyStrings = [];
        foreach (self::installedModules() as $mod) {
            $mdir = _PS_MODULE_DIR_ . $mod;
            if (!is_dir($mdir)) {
                continue;
            }
            foreach (self::files($mdir, ['php', 'tpl', 'twig']) as $f) {
                $ext = Tools::strtolower(pathinfo($f, PATHINFO_EXTENSION));
                $code = (string) @file_get_contents($f);
                if ($code === '' || (strpos($code, 'trans') === false && strpos($code, '{l ') === false && strpos($code, '->l(') === false)) {
                    continue;
                }
                if ($ext === 'php') {
                    foreach (self::extractPhpTrans($code) as $hit) {
                        $sec = self::sectionOf($hit['d']);
                        if ($sec === 'module') {
                            self::add($entries, 'module', self::dotless($hit['d']), self::moduleOfDomain($hit['d']), '', $hit['s'], '', 'code');
                        }
                    }
                    foreach (self::extractPhpLegacy($code) as $hit) {
                        $src = $hit['src'] !== '' ? Tools::strtolower($hit['src']) : $mod;
                        self::add($entries, 'legacy', $mod, $mod, $src, $hit['s'], self::legacyKey($mod, $src, $hit['s']), 'code');
                        $legacyStrings[$mod][] = $hit['s'];
                    }
                } elseif ($ext === 'tpl') {
                    $src = Tools::strtolower(basename($f, '.tpl'));
                    foreach (self::extractTpl($code) as $hit) {
                        if ($hit['d'] !== '') {
                            if (self::sectionOf($hit['d']) === 'module') {
                                self::add($entries, 'module', self::dotless($hit['d']), self::moduleOfDomain($hit['d']), '', $hit['s'], '', 'code');
                            }
                        } elseif ($hit['mod'] !== '') {
                            $m2 = Tools::strtolower($hit['mod']);
                            self::add($entries, 'legacy', $m2, $m2, $src, $hit['s'], self::legacyKey($m2, $src, $hit['s']), 'code');
                            $legacyStrings[$m2][] = $hit['s'];
                        }
                    }
                } else {
                    foreach (self::extractTwig($code) as $hit) {
                        if (self::sectionOf($hit['d']) === 'module') {
                            self::add($entries, 'module', self::dotless($hit['d']), self::moduleOfDomain($hit['d']), '', $hit['s'], '', 'code');
                        }
                    }
                }
            }
            // traducciones nuevas que trae el propio módulo (translations/<locale>/*.xlf): sus textos originales
            foreach ((array) glob($mdir . '/translations/*-*', GLOB_ONLYDIR) as $ld) {
                foreach (self::xlfFiles($ld) as $f) {
                    $domain = self::domainFromXlf($f);
                    if (self::sectionOf($domain) !== 'module') {
                        continue;
                    }
                    foreach (self::readXlf($f) as $src => $unused) {
                        self::add($entries, 'module', self::dotless($domain), self::moduleOfDomain($domain), '', $src, '', 'module');
                    }
                }
            }
        }

        // 4. catálogos propios de los temas (themes/<tema>/translations/…/*.xlf)
        foreach (array_filter([$th['active'], $th['parent']]) as $theme) {
            $tdir = _PS_ALL_THEMES_DIR_ . $theme . '/translations';
            $dirs = is_dir($tdir) ? array_merge([$tdir], (array) glob($tdir . '/*', GLOB_ONLYDIR)) : [];
            foreach ($dirs as $dir) {
                foreach (self::xlfFiles($dir) as $f) {
                    $domain = self::domainFromXlf($f);
                    $sec = self::sectionOf($domain);
                    if ($sec === '' || $sec === 'admin') {
                        continue;
                    }
                    $mod = $sec === 'module' ? self::moduleOfDomain($domain) : '';
                    foreach (self::readXlf($f) as $src => $unused) {
                        self::add($entries, $sec, self::dotless($domain), $mod, '', $src, '', 'theme');
                    }
                }
            }
        }

        // 5. todo lo que ya está traducido en la base de datos, aunque no se haya encontrado en el código
        $rows = Db::getInstance()->executeS('SELECT DISTINCT `domain`, `key` FROM `' . _DB_PREFIX_ . 'translation`');
        foreach ((array) $rows as $r) {
            $sec = self::sectionOf($r['domain']);
            if ($sec === '') {
                continue;
            }
            self::add($entries, $sec, self::dotless($r['domain']), $sec === 'module' ? self::moduleOfDomain($r['domain']) : '', '', (string) $r['key'], '', 'db');
        }

        // idioma en el que están escritos los textos de cada módulo antiguo (muchos propios están en español)
        $legacyLang = [];
        foreach ($legacyStrings as $mod => $list) {
            $legacyLang[$mod] = self::guessLang($list);
        }

        return [
            'v' => self::CACHE_VERSION,
            'built' => date('Y-m-d H:i:s'),
            'themes' => $th,
            'entries' => $entries,
            'legacy_lang' => $legacyLang,
        ];
    }

    public static function installedModules()
    {
        $out = [];
        foreach ((array) Db::getInstance()->executeS('SELECT `name` FROM `' . _DB_PREFIX_ . 'module` ORDER BY `name`') as $r) {
            if (preg_match('/^[a-zA-Z0-9_-]+$/', $r['name']) && is_dir(_PS_MODULE_DIR_ . $r['name'])) {
                $out[] = (string) $r['name'];
            }
        }

        return $out;
    }

    /** archivos de un tipo bajo una carpeta, sin vendor, node_modules, tests ni traducciones */
    protected static function files($dir, array $exts)
    {
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                function ($cur) {
                    $n = $cur->getFilename();
                    if ($cur->isDir()) {
                        return !in_array($n, ['vendor', 'node_modules', 'tests', 'test', 'translations', '_dev', '.git', 'cache', 'lib', 'libs'], true);
                    }

                    return true;
                }
            ));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getSize() < 1500000 && in_array(Tools::strtolower($f->getExtension()), $exts, true)) {
                    $out[] = $f->getPathname();
                }
            }
        } catch (Exception $e) {
        }

        return $out;
    }

    protected static function xlfFiles($dir)
    {
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        try {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && Tools::strtolower($f->getExtension()) === 'xlf') {
                    $out[] = $f->getPathname();
                }
            }
        } catch (Exception $e) {
        }

        return $out;
    }

    /** «ShopThemeActions.es-ES.xlf» o «ShopThemeActions.xlf» → «ShopThemeActions» */
    protected static function domainFromXlf($file)
    {
        $b = basename($file, '.xlf');
        $p = explode('.', $b);

        return $p[0];
    }

    /** @return array [original => traducción] */
    public static function readXlf($file)
    {
        $out = [];
        $prev = libxml_use_internal_errors(true);
        $xml = @simplexml_load_file($file);
        libxml_use_internal_errors($prev);
        if (!$xml) {
            return $out;
        }
        $xml->registerXPathNamespace('x', 'urn:oasis:names:tc:xliff:document:1.2');
        $units = $xml->xpath('//x:trans-unit');
        if (!$units) {
            $units = $xml->xpath('//trans-unit');
        }
        foreach ((array) $units as $u) {
            $src = (string) $u->source;
            if ($src === '') {
                continue;
            }
            $out[$src] = isset($u->target) ? (string) $u->target : '';
        }

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /*  Extracción                                                         */
    /* ------------------------------------------------------------------ */

    /** quita los escapes de una cadena entre comillas (PHP o Smarty) */
    protected static function unq($s, $quote)
    {
        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $s);
        }

        return stripcslashes($s);
    }

    /** {l s='...' d='...'} y {l s='...' mod='...'} */
    public static function extractTpl($code)
    {
        $out = [];
        if (!preg_match_all('/\{l\s+s=(\'|")((?:\\\\.|(?!\1).)*)\1([^}]*)\}/s', $code, $m, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($m as $x) {
            $rest = $x[3];
            $d = preg_match('/\bd=([\'"])([A-Za-z0-9.]+)\1/', $rest, $dm) ? $dm[2] : '';
            $mod = preg_match('/\bmod=([\'"])([A-Za-z0-9_-]+)\1/', $rest, $mm) ? $mm[2] : '';
            if ($d === '' && $mod === '') {
                continue;
            }
            $out[] = ['s' => self::unq($x[2], $x[1]), 'd' => $d, 'mod' => $mod];
        }

        return $out;
    }

    /** ->trans('...', [...], 'Modules.X.Y') */
    public static function extractPhpTrans($code)
    {
        $out = [];
        if (!preg_match_all('/->trans\(\s*(\'|")((?:\\\\.|(?!\1).)*)\1\s*,/s', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $out;
        }
        foreach ($m as $x) {
            $after = substr($code, $x[0][1] + strlen($x[0][0]), 600);
            $cut = strpos($after, 'trans(');
            if ($cut !== false) {
                $after = substr($after, 0, $cut);
            }
            if (preg_match('/[\'"]((?:Modules|Admin|Shop|Emails)\.[A-Za-z0-9]+(?:\.[A-Za-z0-9]+)?)[\'"]/', $after, $dm)) {
                $out[] = ['s' => self::unq($x[2][0], $x[1][0]), 'd' => $dm[1]];
            }
        }

        return $out;
    }

    /** ->l('...') y ->l('...', 'archivo') */
    public static function extractPhpLegacy($code)
    {
        $out = [];
        if (!preg_match_all('/->l\(\s*(\'|")((?:\\\\.|(?!\1).)*)\1\s*(?:,\s*(\'|")([A-Za-z0-9_.-]*)\3)?/s', $code, $m, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($m as $x) {
            if ($x[1] === '"' && strpos($x[2], '$') !== false) {
                continue; // cadena con variables: no se puede traducir con clave fija
            }
            $out[] = ['s' => self::unq($x[2], $x[1]), 'src' => isset($x[4]) ? $x[4] : ''];
        }

        return $out;
    }

    /** {{ '...'|trans({}, 'Modules.X.Y') }} y {% trans ... %} sencillos */
    public static function extractTwig($code)
    {
        $out = [];
        if (preg_match_all('/(\'|")((?:\\\\.|(?!\1).)*)\1\s*\|\s*trans\s*\(\s*(?:\{[^}]*\}|\[[^\]]*\])\s*,\s*(\'|")([A-Za-z0-9.]+)\3/s', $code, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = ['s' => self::unq($x[2], $x[1]), 'd' => $x[4]];
            }
        }
        // {% trans_default_domain 'Modules.X.Admin' %} y luego 'texto'|trans o 'texto'|trans({…})
        if (preg_match('/\{%\s*trans_default_domain\s+(\'|")([A-Za-z0-9.]+)\1/', $code, $dm)
            && preg_match_all('/(\'|")((?:\\\\.|(?!\1).)*)\1\s*\|\s*trans(?!\s*\(\s*(?:\{[^}]*\}|\[[^\]]*\])\s*,)/s', $code, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $out[] = ['s' => self::unq($x[2], $x[1]), 'd' => $dm[2]];
            }
        }

        return $out;
    }

    /** clave del sistema antiguo, igual que Translate::getModuleTranslation */
    public static function legacyKey($module, $source, $string)
    {
        $s = preg_replace("/\\\\*'/", "\\'", $string);

        return Tools::strtolower('<{' . $module . '}prestashop>' . $source) . '_' . md5($s);
    }

    /** idioma de un grupo de textos: es / fr / pt / en (por palabras frecuentes) */
    public static function guessLang(array $list)
    {
        $words = [
            'es' => [' de ', ' la ', ' el ', ' los ', ' las ', ' para ', ' con ', ' por ', ' una ', ' del ', ' que ', 'ción', 'ñ', ' guardar', ' pedido', ' añadir', ' no se '],
            'fr' => [' le ', ' les ', ' des ', ' pour ', ' avec ', ' une ', ' du ', ' est ', 'é', 'è', ' commande', ' ajouter'],
            'pt' => [' o ', ' os ', ' para ', ' com ', ' uma ', ' do ', ' da ', 'ção', 'ã', ' encomenda'],
            'en' => [' the ', ' of ', ' to ', ' and ', ' for ', ' with ', ' your ', ' is ', ' not ', ' this ', ' order', ' add ', ' save'],
        ];
        $score = array_fill_keys(array_keys($words), 0);
        foreach (array_slice($list, 0, 400) as $t) {
            $t = ' ' . Tools::strtolower((string) $t) . ' ';
            foreach ($words as $lang => $ws) {
                foreach ($ws as $w) {
                    if (strpos($t, $w) !== false) {
                        ++$score[$lang];
                    }
                }
            }
        }
        arsort($score);
        $best = key($score);

        return $score[$best] > 0 ? $best : 'en';
    }

    /* ------------------------------------------------------------------ */
    /*  Traducciones que ya hay                                            */
    /* ------------------------------------------------------------------ */

    /** paquete de idioma de PrestaShop + catálogos de los temas y módulos para un locale: [dominio => [original => traducción]] */
    public static function pack($locale)
    {
        if (isset(self::$packs[$locale])) {
            return self::$packs[$locale];
        }
        $file = self::cacheDir() . 'pack_' . preg_replace('/[^A-Za-z0-9_-]/', '', $locale) . '.json';
        if (is_file($file) && filemtime($file) > time() - 86400 * 7) {
            $p = json_decode((string) file_get_contents($file), true);
            if (is_array($p)) {
                return self::$packs[$locale] = $p;
            }
        }
        $p = [];
        $dirs = [self::coreDir() . '/' . $locale];
        $th = self::themes();
        foreach (array_filter([$th['parent'], $th['active']]) as $t) {
            $dirs[] = _PS_ALL_THEMES_DIR_ . $t . '/translations/' . $locale;
            $dirs[] = _PS_ALL_THEMES_DIR_ . $t . '/translations';
        }
        foreach (self::installedModules() as $m) {
            $dirs[] = _PS_MODULE_DIR_ . $m . '/translations/' . $locale;
        }
        foreach ($dirs as $dir) {
            foreach (self::xlfFiles($dir) as $f) {
                if (strpos(basename($f), '.' . $locale . '.') === false && basename(dirname($f)) !== $locale) {
                    continue;
                }
                $d = self::domainFromXlf($f);
                foreach (self::readXlf($f) as $src => $tgt) {
                    if ($tgt !== '') {
                        $p[$d][$src] = $tgt;
                    }
                }
            }
        }
        @file_put_contents($file, json_encode($p));

        return self::$packs[$locale] = $p;
    }

    /** traducciones guardadas en la base de datos para un idioma: [dominio][original][tema o ''] = traducción */
    public static function dbTranslations($idLang)
    {
        $out = [];
        $rows = Db::getInstance()->executeS('SELECT `key`, `translation`, `domain`, `theme` FROM `' . _DB_PREFIX_ . 'translation` WHERE `id_lang` = ' . (int) $idLang);
        foreach ((array) $rows as $r) {
            $out[$r['domain']][$r['key']][(string) $r['theme']] = (string) $r['translation'];
        }

        return $out;
    }

    public static function legacyFile($module, $iso)
    {
        return _PS_MODULE_DIR_ . $module . '/translations/' . $iso . '.php';
    }

    /** traducciones del sistema antiguo de un módulo: [clave => traducción] (sin ejecutar el archivo) */
    public static function legacyTranslations($module, $iso)
    {
        $k = $module . '|' . $iso;
        if (isset(self::$legacyFiles[$k])) {
            return self::$legacyFiles[$k];
        }
        $out = [];
        $file = self::legacyFile($module, $iso);
        if (is_file($file)) {
            $code = (string) file_get_contents($file);
            if (preg_match_all('/\$_MODULE\[\s*(\'|")(.+?)\1\s*\]\s*=\s*(\'|")((?:\\\\.|(?!\3).)*)\3\s*;/s', $code, $m, PREG_SET_ORDER)) {
                foreach ($m as $x) {
                    $out[Tools::strtolower(self::unq($x[2], $x[1]))] = stripslashes(self::unq($x[4], $x[3]));
                }
            }
        }

        return self::$legacyFiles[$k] = $out;
    }

    public static function forgetLegacy($module, $iso)
    {
        unset(self::$legacyFiles[$module . '|' . $iso]);
    }
}
