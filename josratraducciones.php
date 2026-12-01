<?php
/**
 * Josra Traducciones
 *
 * Ver, editar, exportar e importar (CSV) las traducciones de PrestaShop 1.7 a 9 por tema, back-office, correos
 * y cada módulo (sus dos sistemas juntos), traducir lo que falta con la API de DeepL (Free o Pro) y traducir
 * el catálogo automáticamente (productos, categorías, características, atributos, fabricantes y CMS) con un cron.
 * Todo cambio de textos queda en un lote que se puede deshacer.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/JtCatalog.php';
require_once __DIR__ . '/classes/JtStore.php';
require_once __DIR__ . '/classes/JtDeepl.php';
require_once __DIR__ . '/classes/JtCsv.php';
require_once __DIR__ . '/classes/JtAuto.php';
require_once __DIR__ . '/classes/JosratraduccionesUpdater.php';

class Josratraducciones extends Module
{
    protected static $defaults = [
        'JT_DEEPL_KEY' => '',
        'JT_FORMALITY' => 'less',
        'JT_SHOP_SCOPE' => 'active',
        'JT_LEGACY_SRC' => 'auto',
        'JT_NOTRANS' => "PrestaShop\nPayPal\nBizum\nRedsys",
        'JT_FORCED' => '',
        'JT_LANGMAP' => '{}',
        'JT_AUTO_ON' => 0,
        'JT_AUTO_SRC' => 0,
        'JT_AUTO_TARGETS' => '',
        'JT_AUTO_GROUPS' => '',
        'JT_AUTO_RUN_CHARS' => 20000,
        'JT_AUTO_MONTH_MAX' => 0,
    ];

    /** claves que se borran al desinstalar (además de las de arriba) */
    protected static $runtime = ['JT_AUTO_TOKEN', 'JT_AUTO_LAST', 'JT_AUTO_MONTH', 'JT_AUTO_CHARS', 'JT_AUTO_PAUSE'];

    public function __construct()
    {
        $this->name = 'josratraducciones';
        $this->tab = 'administration';
        $this->version = '1.3.0';
        $this->author = 'Josra';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = ['min' => '1.7.0.0', 'max' => _PS_VERSION_];
        parent::__construct();
        $this->displayName = 'Josra Traducciones';
        $this->description = 'Traducciones de la tienda por tema, back-office, correos y módulos: editar, exportar/importar en CSV, traducir con DeepL, deshacer y traducir el catálogo automáticamente.';
        $this->confirmUninstall = '¿Desinstalar? Las traducciones ya guardadas en la tienda se quedan; se borra el historial de lotes (ya no se podrán deshacer) y el control de la traducción automática.';
    }

    /* ------------------------------------------------------------------ */
    /*  Instalación                                                        */
    /* ------------------------------------------------------------------ */

    public function install()
    {
        if (!parent::install() || !$this->installDb() || !$this->getUpdater()->registerHooks()) {
            return false;
        }
        $this->setDefaults();

        return true;
    }

    public function setDefaults()
    {
        foreach (self::$defaults as $k => $v) {
            if (Configuration::get($k) === false) {
                Configuration::updateValue($k, $v);
            }
        }
    }

    /** también la usa la actualización: crea lo que falte y no toca lo que ya hay */
    public function installDb()
    {
        $p = _DB_PREFIX_;
        $e = _MYSQL_ENGINE_;
        $sql = [
            "CREATE TABLE IF NOT EXISTS `{$p}jt_batch` (
                `id_batch` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `date_add` DATETIME NOT NULL,
                `kind` VARCHAR(20) NOT NULL DEFAULT '',
                `section` VARCHAR(80) NOT NULL DEFAULT '',
                `id_lang` INT UNSIGNED NOT NULL DEFAULT 0,
                `label` VARCHAR(255) NOT NULL DEFAULT '',
                `rows` INT UNSIGNED NOT NULL DEFAULT 0,
                `id_employee` INT UNSIGNED NOT NULL DEFAULT 0,
                `undone_at` DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`id_batch`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}jt_batch_row` (
                `id_row` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `id_batch` INT UNSIGNED NOT NULL,
                `store` VARCHAR(10) NOT NULL DEFAULT 'db',
                `id_lang` INT UNSIGNED NOT NULL DEFAULT 0,
                `domain` VARCHAR(255) NOT NULL DEFAULT '',
                `theme` VARCHAR(64) NULL DEFAULT NULL,
                `module` VARCHAR(64) NOT NULL DEFAULT '',
                `iso` VARCHAR(10) NOT NULL DEFAULT '',
                `lkey` VARCHAR(255) NOT NULL DEFAULT '',
                `original` TEXT NOT NULL,
                `old_value` TEXT NULL,
                `new_value` TEXT NULL,
                PRIMARY KEY (`id_row`),
                KEY `id_batch` (`id_batch`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}jt_cache` (
                `hash` CHAR(40) NOT NULL,
                `target` VARCHAR(10) NOT NULL DEFAULT '',
                `translated` MEDIUMTEXT NOT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`hash`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS `{$p}jt_content` (
                `entity` VARCHAR(32) NOT NULL,
                `id` INT UNSIGNED NOT NULL,
                `id_shop` INT UNSIGNED NOT NULL DEFAULT 0,
                `field` VARCHAR(64) NOT NULL,
                `id_lang` INT UNSIGNED NOT NULL,
                `src_hash` VARCHAR(40) NOT NULL DEFAULT '',
                `out_hash` VARCHAR(40) NOT NULL DEFAULT '',
                `manual` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`entity`, `id`, `id_shop`, `field`, `id_lang`),
                KEY `lang_manual` (`id_lang`, `manual`)
            ) ENGINE={$e} DEFAULT CHARSET=utf8mb4",
        ];
        foreach ($sql as $q) {
            if (!Db::getInstance()->execute($q)) {
                $this->_errors[] = 'No se pudo crear una tabla del módulo: ' . Db::getInstance()->getMsgError();

                return false;
            }
        }
        // instalaciones viejas: «section» era de 20 y ahora guarda «m:nombre_del_modulo»
        $col = Db::getInstance()->getRow('SHOW COLUMNS FROM `' . $p . 'jt_batch` LIKE \'section\'');
        if ($col && preg_match('/\((\d+)\)/', $col['Type'], $m) && (int) $m[1] < 80) {
            Db::getInstance()->execute('ALTER TABLE `' . $p . 'jt_batch` MODIFY `section` VARCHAR(80) NOT NULL DEFAULT \'\'');
        }

        return true;
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();
        foreach (['JOSRATRADUCCIONES_UPD_TS', 'JOSRATRADUCCIONES_UPD_INFO', 'JOSRATRADUCCIONES_UPD_SU', 'JOSRATRADUCCIONES_UPD_LT'] as $k) {
            Configuration::deleteByName($k);
        }
        foreach (['jt_batch', 'jt_batch_row', 'jt_cache', 'jt_content'] as $t) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $t . '`');
        }
        foreach (array_merge(array_keys(self::$defaults), self::$runtime) as $k) {
            Configuration::deleteByName($k);
        }
        $dir = rtrim(_PS_CACHE_DIR_, '/\\') . '/josratraducciones';
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }

        return parent::uninstall();
    }

    /* ------------------------------------------------------------------ */
    /*  Actualizaciones (servidor de actualizaciones de Josra)             */
    /* ------------------------------------------------------------------ */

    public function getUpdater()
    {
        return new JosratraduccionesUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /* ------------------------------------------------------------------ */
    /*  Página del módulo                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * URL completa de la configuración del módulo. En PrestaShop 8/9 la configuración va por ruta Symfony
     * (index.php/improve/modules/...): una dirección relativa como AdminController::$currentIndex se resuelve
     * contra esa ruta y el servidor (nginx de Plesk) devuelve «Not Found» al guardar.
     */
    protected function baseUrl()
    {
        $params = ['configure' => $this->name, 'tab_module' => $this->tab, 'module_name' => $this->name];
        if (version_compare(_PS_VERSION_, '1.7.5.0', '>=')) {
            $url = $this->context->link->getAdminLink('AdminModules', true, [], $params);
        } else {
            $url = $this->context->link->getAdminLink('AdminModules', true);
        }
        if (strpos($url, 'configure=') === false && strpos($url, '/configure/') === false) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($params);
        }

        return $url;
    }

    public function getContent()
    {
        if (Tools::getValue('jt_ajax')) {
            $this->ajax();
            exit;
        }
        $updater = $this->getUpdater();
        $out = $updater->processRequest();
        if (Tools::isSubmit('submitJtConfig')) {
            $out .= $this->saveConfig();
        } elseif (Tools::isSubmit('submitJtAuto')) {
            $out .= $this->saveAuto();
        }
        $this->context->controller->addCSS($this->_path . 'views/css/admin.css?v=' . $this->version);
        $this->context->controller->addJS($this->_path . 'views/js/admin.js?v=' . $this->version);

        $langs = [];
        foreach (JtStore::languages() as $l) {
            $l['deepl'] = JtDeepl::targetFor($l['iso']);
            $langs[] = $l;
        }
        $th = JtCatalog::themes();
        $hasKey = JtDeepl::fromConfig()->hasKey();
        try {
            $sels = JtStore::selections();
        } catch (Exception $e) {
            $sels = [];
            $out .= $this->displayError('No se pudieron leer los textos de la tienda: ' . $e->getMessage());
        }
        $this->context->smarty->assign([
            'jt_json' => json_encode([
                'url' => $this->baseUrl(),
                'langs' => $langs,
                'scope' => (string) Configuration::get('JT_SHOP_SCOPE'),
                'themes' => $th,
                'hasKey' => $hasKey,
                'auto' => JtAuto::enabled(),
            ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
            'jt_sels' => $sels,
            'jt_langs' => $langs,
            'jt_default_lang' => (int) Configuration::get('PS_LANG_DEFAULT'),
            'jt_themes' => $th,
            'jt_has_key' => $hasKey,
        ]);

        $forms = $this->display(__FILE__, 'views/templates/admin/main.tpl') . $this->renderConfig() . $this->renderAuto();
        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available']) ? $out . $panel . $forms : $out . $forms . $panel;
    }

    protected function saveConfig()
    {
        $errors = [];
        $key = trim((string) Tools::getValue('JT_DEEPL_KEY'));
        if (Tools::getValue('JT_DEEPL_KEY_DEL')) {
            Configuration::updateValue('JT_DEEPL_KEY', '');
        } elseif ($key !== '') {
            try {
                (new JtDeepl($key))->usage();
                Configuration::updateValue('JT_DEEPL_KEY', $key);
            } catch (Exception $e) {
                $errors[] = 'La clave de DeepL no se ha guardado: ' . $e->getMessage();
            }
        }
        $form = (string) Tools::getValue('JT_FORMALITY');
        Configuration::updateValue('JT_FORMALITY', in_array($form, ['less', 'more', 'default'], true) ? $form : 'less');
        Configuration::updateValue('JT_SHOP_SCOPE', Tools::getValue('JT_SHOP_SCOPE') === 'all' ? 'all' : 'active');
        $src = (string) Tools::getValue('JT_LEGACY_SRC');
        Configuration::updateValue('JT_LEGACY_SRC', preg_match('/^(auto|[a-z]{2})$/', $src) ? $src : 'auto');
        Configuration::updateValue('JT_NOTRANS', (string) Tools::getValue('JT_NOTRANS'));
        $forced = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) Tools::getValue('JT_FORCED')) as $i => $l) {
            if (trim($l) === '') {
                continue;
            }
            if (count(array_map('trim', explode('|', $l))) !== 3) {
                $errors[] = 'Términos fijos, línea ' . ($i + 1) . ' («' . Tools::safeOutput($l) . '»): tiene que ser «idioma | original | traducción».';
                continue;
            }
            $forced[] = trim($l);
        }
        Configuration::updateValue('JT_FORCED', implode("\n", $forced));
        $map = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) Tools::getValue('JT_LANGMAP')) as $i => $l) {
            $l = trim($l);
            if ($l === '') {
                continue;
            }
            if (!preg_match('/^([a-z]{2,3})\s*[=:]\s*([A-Za-z]{2}(?:-[A-Za-z]{2,4})?)$/', $l, $m)) {
                $errors[] = 'Códigos de DeepL, línea ' . ($i + 1) . ' («' . Tools::safeOutput($l) . '»): tiene que ser «iso = CÓDIGO», p. ej. «pt = PT-BR».';
                continue;
            }
            $map[$m[1]] = Tools::strtoupper($m[2]);
        }
        Configuration::updateValue('JT_LANGMAP', json_encode($map));

        return $errors ? $this->displayError(implode('<br>', $errors)) : $this->displayConfirmation('Configuración guardada.');
    }

    protected function renderConfig()
    {
        $key = (string) Configuration::get('JT_DEEPL_KEY');
        $masked = $key === '' ? 'ninguna' : Tools::substr($key, 0, 4) . str_repeat('•', 8) . Tools::substr($key, -4) . (substr($key, -3) === ':fx' ? ' (Free)' : ' (Pro)');
        $mapLines = [];
        foreach ((array) json_decode((string) Configuration::get('JT_LANGMAP'), true) as $iso => $code) {
            $mapLines[] = $iso . ' = ' . $code;
        }
        $effective = [];
        foreach (JtStore::languages() as $l) {
            $t = JtDeepl::targetFor($l['iso']);
            $effective[] = $l['iso'] . ' → ' . ($t !== '' ? $t : 'sin código (DeepL no lo traduce)');
        }
        $th = JtCatalog::themes();
        $fields = [
            'form' => [
                'legend' => ['title' => 'Configuración', 'icon' => 'icon-cogs'],
                'input' => [
                    ['type' => 'password', 'name' => 'JT_DEEPL_KEY', 'label' => 'Clave de la API de DeepL', 'desc' => 'Clave guardada: ' . $masked . '. Déjelo vacío para no cambiarla. La gratis (DeepL API Free) termina en «:fx». Al guardar se comprueba con DeepL.'],
                    ['type' => 'switch', 'name' => 'JT_DEEPL_KEY_DEL', 'label' => 'Quitar la clave guardada', 'is_bool' => true, 'values' => [['id' => 'kd_on', 'value' => 1, 'label' => 'Sí'], ['id' => 'kd_off', 'value' => 0, 'label' => 'No']]],
                    ['type' => 'select', 'name' => 'JT_FORMALITY', 'label' => 'Trato al cliente', 'desc' => 'Para español, francés, portugués, alemán, italiano… (en inglés no cambia nada).', 'options' => ['query' => [
                        ['id' => 'less', 'name' => 'Tú (informal)'], ['id' => 'more', 'name' => 'Usted (formal)'], ['id' => 'default', 'name' => 'Lo que decida DeepL'],
                    ], 'id' => 'id', 'name' => 'name']],
                    ['type' => 'select', 'name' => 'JT_SHOP_SCOPE', 'label' => 'Textos de «Tienda y tema» se guardan en', 'desc' => 'Tema activo: ' . ($th['active'] !== '' ? $th['active'] : '?') . ($th['parent'] !== '' ? ' (hijo de ' . $th['parent'] . ')' : '') . '. PrestaShop solo carga las traducciones del tema activo o las de «todos los temas»; las del tema padre no se ven.', 'options' => ['query' => [
                        ['id' => 'active', 'name' => 'El tema activo (igual que Internacional > Traducciones)'], ['id' => 'all', 'name' => 'Todos los temas (siguen valiendo si cambia de tema)'],
                    ], 'id' => 'id', 'name' => 'name']],
                    ['type' => 'select', 'name' => 'JT_LEGACY_SRC', 'label' => 'Idioma original de los módulos antiguos', 'desc' => 'Muchos módulos propios están escritos en español. «Detectar» lo adivina por las palabras de cada módulo.', 'options' => ['query' => [
                        ['id' => 'auto', 'name' => 'Detectar en cada módulo'], ['id' => 'en', 'name' => 'Inglés'], ['id' => 'es', 'name' => 'Español'], ['id' => 'fr', 'name' => 'Francés'], ['id' => 'pt', 'name' => 'Portugués'],
                    ], 'id' => 'id', 'name' => 'name']],
                    ['type' => 'textarea', 'name' => 'JT_NOTRANS', 'label' => 'No traducir nunca', 'rows' => 4, 'desc' => 'Una palabra o frase por línea (marcas, nombres de la tienda…). DeepL las deja tal cual.'],
                    ['type' => 'textarea', 'name' => 'JT_FORCED', 'label' => 'Traducir siempre así', 'rows' => 4, 'desc' => 'Una por línea: «idioma | original | traducción», p. ej. «es | cart | cesta» o «pt | Pit Bike | Pit Bike».'],
                    ['type' => 'textarea', 'name' => 'JT_LANGMAP', 'label' => 'Códigos de DeepL por idioma', 'rows' => 3, 'desc' => 'Solo si quiere cambiar el que se usa o añadir un idioma: «iso = CÓDIGO», p. ej. «pt = PT-BR», «en = EN-US». Ahora: ' . implode(', ', $effective) . '.'],
                ],
                'submit' => ['title' => 'Guardar', 'name' => 'submitJtConfig'],
            ],
        ];
        $h = new HelperForm();
        $h->module = $this;
        $h->name_controller = $this->name;
        $h->identifier = $this->identifier;
        $h->token = Tools::getAdminTokenLite('AdminModules');
        $h->currentIndex = $this->baseUrl(); // completa: la relativa da «Not Found» en PS 8/9
        $h->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $h->submit_action = 'submitJtConfig';
        $h->fields_value = [
            'JT_DEEPL_KEY' => '',
            'JT_DEEPL_KEY_DEL' => 0,
            'JT_FORMALITY' => Configuration::get('JT_FORMALITY'),
            'JT_SHOP_SCOPE' => Configuration::get('JT_SHOP_SCOPE'),
            'JT_LEGACY_SRC' => Configuration::get('JT_LEGACY_SRC'),
            'JT_NOTRANS' => Configuration::get('JT_NOTRANS'),
            'JT_FORCED' => Configuration::get('JT_FORCED'),
            'JT_LANGMAP' => implode("\n", $mapLines),
        ];

        return $h->generateForm([$fields]);
    }

    /* ------------------------------------------------------------------ */
    /*  Traducción automática del catálogo                                 */
    /* ------------------------------------------------------------------ */

    protected function saveAuto()
    {
        $errors = [];
        $src = (int) Tools::getValue('JT_AUTO_SRC');
        if ($src && !JtStore::lang($src)) {
            $errors[] = 'El idioma de origen no existe.';
            $src = 0;
        }
        $targets = [];
        foreach (JtStore::languages() as $l) {
            if ($l['id'] !== $src && Tools::getValue('JT_AUTO_TARGETS_' . $l['id'])) {
                $targets[] = $l['id'];
            }
        }
        $groups = [];
        foreach (array_keys(JtAuto::$groups) as $g) {
            if (Tools::getValue('JT_AUTO_GROUPS_' . $g)) {
                $groups[] = $g;
            }
        }
        $on = (int) (bool) Tools::getValue('JT_AUTO_ON');
        if ($on && (!$src || !$targets)) {
            $errors[] = 'No se ha activado: elija el idioma de origen y al menos un idioma al que traducir.';
            $on = 0;
        }
        if ($on && !JtDeepl::fromConfig()->hasKey()) {
            $errors[] = 'No se ha activado: falta la clave de DeepL (en «Configuración»).';
            $on = 0;
        }
        if (!$groups) {
            $errors[] = 'No había nada marcado en «Qué se traduce»: se dejan todos.';
            $groups = array_keys(JtAuto::$groups);
        }
        Configuration::updateValue('JT_AUTO_SRC', $src);
        Configuration::updateValue('JT_AUTO_TARGETS', implode(',', $targets));
        Configuration::updateValue('JT_AUTO_GROUPS', implode(',', $groups));
        Configuration::updateValue('JT_AUTO_ON', $on);
        Configuration::updateValue('JT_AUTO_RUN_CHARS', max(1000, (int) Tools::getValue('JT_AUTO_RUN_CHARS')));
        Configuration::updateValue('JT_AUTO_MONTH_MAX', max(0, (int) Tools::getValue('JT_AUTO_MONTH_MAX')));

        return $errors
            ? $this->displayWarning(implode('<br>', $errors))
            : $this->displayConfirmation('Traducción automática guardada' . ($on ? ' y activada: el cron hará el resto.' : '.'));
    }

    protected function renderAuto()
    {
        $langs = JtStore::languages();
        $langOpts = [['id' => 0, 'name' => '— Elegir —']];
        $targetOpts = [];
        foreach ($langs as $l) {
            $name = $l['name'] . ' (' . $l['iso'] . ')' . ($l['active'] ? '' : ' — inactivo');
            $langOpts[] = ['id' => $l['id'], 'name' => $name];
            $targetOpts[] = ['id' => $l['id'], 'name' => $name . (JtDeepl::targetFor($l['iso']) === '' ? ' — DeepL no lo traduce' : '')];
        }
        $groupOpts = [];
        foreach (JtAuto::$groups as $g => $label) {
            $groupOpts[] = ['id' => $g, 'name' => $label];
        }
        $cron = JtAuto::cronUrl();
        $fields = [
            'form' => [
                'legend' => ['title' => 'Traducción automática del catálogo', 'icon' => 'icon-refresh'],
                'description' => 'Traduce con DeepL productos, categorías, características, atributos, fabricantes y páginas CMS del idioma de origen a los que marque. Solo traduce lo nuevo o lo que cambia en el origen; lo que alguien retoque a mano ya no se vuelve a tocar.',
                'input' => [
                    ['type' => 'switch', 'name' => 'JT_AUTO_ON', 'label' => 'Activada', 'is_bool' => true, 'desc' => 'Con el cron de abajo. Desactivada, solo se traduce con el botón «Traducir ahora lo pendiente».', 'values' => [['id' => 'ao_on', 'value' => 1, 'label' => 'Sí'], ['id' => 'ao_off', 'value' => 0, 'label' => 'No']]],
                    ['type' => 'select', 'name' => 'JT_AUTO_SRC', 'label' => 'Idioma de origen', 'desc' => 'El idioma en que se escribe el catálogo (aunque esté desactivado en la tienda).', 'options' => ['query' => $langOpts, 'id' => 'id', 'name' => 'name']],
                    ['type' => 'checkbox', 'name' => 'JT_AUTO_TARGETS', 'label' => 'Traducir a', 'desc' => 'El de origen se ignora aunque se marque.', 'values' => ['query' => $targetOpts, 'id' => 'id', 'name' => 'name']],
                    ['type' => 'checkbox', 'name' => 'JT_AUTO_GROUPS', 'label' => 'Qué se traduce', 'values' => ['query' => $groupOpts, 'id' => 'id', 'name' => 'name']],
                    ['type' => 'text', 'name' => 'JT_AUTO_RUN_CHARS', 'label' => 'Caracteres por pasada', 'class' => 'fixed-width-md', 'desc' => 'Máximo que se envía a DeepL en cada pasada del cron o del botón (mínimo 1.000).'],
                    ['type' => 'text', 'name' => 'JT_AUTO_MONTH_MAX', 'label' => 'Máximo al mes', 'class' => 'fixed-width-md', 'desc' => 'Caracteres al mes que puede gastar la traducción automática. 0 = sin límite (hasta que DeepL diga que no queda cupo).'],
                    ['type' => 'html', 'name' => 'jt_cron', 'label' => 'Cron', 'html_content' => '<input type="text" class="form-control" readonly onclick="this.select()" value="' . Tools::safeOutput($cron) . '"><p class="help-block">En Plesk &gt; Tareas programadas, cada 5 minutos, «Obtener una URL» con esta dirección. La dirección lleva una clave: no la publique.</p>'],
                ],
                'submit' => ['title' => 'Guardar', 'name' => 'submitJtAuto'],
            ],
        ];
        $values = [
            'JT_AUTO_ON' => (int) Configuration::get('JT_AUTO_ON'),
            'JT_AUTO_SRC' => (int) Configuration::get('JT_AUTO_SRC'),
            'JT_AUTO_RUN_CHARS' => (int) Configuration::get('JT_AUTO_RUN_CHARS') ?: 20000,
            'JT_AUTO_MONTH_MAX' => (int) Configuration::get('JT_AUTO_MONTH_MAX'),
        ];
        $targets = array_map('intval', explode(',', (string) Configuration::get('JT_AUTO_TARGETS')));
        foreach ($langs as $l) {
            $values['JT_AUTO_TARGETS_' . $l['id']] = in_array($l['id'], $targets, true);
        }
        foreach (JtAuto::groupsOn() as $g) {
            $values['JT_AUTO_GROUPS_' . $g] = true;
        }
        $h = new HelperForm();
        $h->module = $this;
        $h->name_controller = $this->name . '_auto';
        $h->identifier = $this->identifier;
        $h->token = Tools::getAdminTokenLite('AdminModules');
        $h->currentIndex = $this->baseUrl();
        $h->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $h->submit_action = 'submitJtAuto';
        $h->fields_value = $values;

        return $h->generateForm([$fields]);
    }

    /* ------------------------------------------------------------------ */
    /*  AJAX (parámetros con prefijo jt_)                                  */
    /* ------------------------------------------------------------------ */

    protected function json($data)
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data);
    }

    protected function v($name, $default = '')
    {
        return Tools::getValue('jt_' . $name, $default);
    }

    protected function filters()
    {
        $f = (string) $this->v('filter', 'all');

        return [
            'filter' => in_array($f, ['all', 'missing', 'mine'], true) ? $f : 'all',
            'q' => (string) $this->v('q', ''),
            'page' => max(1, (int) $this->v('page', 1)),
        ];
    }

    /** lo elegido en «Qué traducir»: theme | admin | mail | m:<módulo> */
    protected function sel()
    {
        $sel = (string) $this->v('sel');
        if (!JtStore::validSel($sel)) {
            throw new Exception('Elija qué traducir (no se reconoce «' . Tools::safeOutput($sel) . '»).');
        }

        return $sel;
    }

    protected function langOrFail($idLang)
    {
        $lang = JtStore::lang((int) $idLang);
        if (!$lang) {
            throw new Exception('Idioma no válido.');
        }

        return $lang;
    }

    protected function ajax()
    {
        @set_time_limit(300);
        $action = (string) $this->v('action');
        if ($action === 'export') {
            try {
                list($name, $csv) = JtCsv::export($this->sel(), (int) $this->v('id_lang'));
                while (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
                header('Content-Length: ' . strlen($csv));
                echo $csv;
            } catch (Exception $e) {
                while (ob_get_level() > 0) {
                    @ob_end_clean();
                }
                header('Content-Type: text/plain; charset=utf-8');
                echo 'No se pudo exportar: ' . $e->getMessage();
            }

            return;
        }
        try {
            $this->json(['ok' => true] + $this->ajaxAction($action));
        } catch (Throwable $e) {
            $this->json(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    protected function ajaxAction($action)
    {
        switch ($action) {
            case 'list':
                $sel = $this->sel();
                $r = JtStore::listing($sel, (int) $this->v('id_lang'), $this->filters());
                if ($sel === 'theme') {
                    $r['parent_count'] = JtStore::parentCount();
                }
                $c = JtCatalog::get();
                $r['built'] = $c['built'];

                return $r;

            case 'save':
                $items = json_decode((string) $this->v('items'), true);
                if (!is_array($items) || !$items) {
                    throw new Exception('No hay cambios que guardar.');
                }
                $sel = $this->sel();
                $lang = $this->langOrFail($this->v('id_lang'));
                $batch = JtStore::newBatch('edit', $sel, $lang['id'], 'Edición a mano (' . count($items) . ' texto' . (count($items) > 1 ? 's' : '') . ')');
                list($saved, $errors) = JtStore::saveMany($lang['id'], array_map('strval', $items), $batch);

                return ['saved' => $saved, 'errors' => $errors, 'batch' => $batch];

            case 'deepl_one':
                $uid = (string) $this->v('uid');
                $c = JtCatalog::get();
                if (!isset($c['entries'][$uid])) {
                    throw new Exception('Texto no encontrado: pulse «Volver a leer los textos».');
                }
                $e = $c['entries'][$uid];
                $lang = $this->langOrFail($this->v('id_lang'));
                list($done, $errors) = JtDeepl::fromConfig()->translate([$uid => $e['o']], $lang['iso'], JtStore::sourceLang($e));
                if (isset($errors[$uid])) {
                    throw new Exception($errors[$uid]);
                }

                return ['text' => isset($done[$uid]) ? $done[$uid] : ''];

            case 'deepl_start':
                $sel = $this->sel();
                $lang = $this->langOrFail($this->v('id_lang'));
                if (JtDeepl::targetFor($lang['iso']) === '') {
                    throw new Exception('DeepL no traduce al idioma «' . $lang['iso'] . '»: póngale su código en «Códigos de DeepL por idioma».');
                }
                $deepl = JtDeepl::fromConfig();
                if (!$deepl->hasKey()) {
                    throw new Exception('Falta la clave de la API de DeepL (abajo, en Configuración).');
                }
                list($uids, $chars) = JtStore::missingUids($sel, $lang['id'], $this->filters());
                if (!$uids) {
                    return ['job' => '', 'total' => 0, 'chars' => 0];
                }
                try {
                    $usage = $deepl->usage();
                } catch (Exception $ex) {
                    $usage = null;
                }
                if (!$this->v('go')) {
                    return ['job' => '', 'total' => count($uids), 'chars' => $chars, 'usage' => $usage];
                }
                $batch = JtStore::newBatch('deepl', $sel, $lang['id'], 'DeepL: ' . JtStore::selName($sel) . ' → ' . $lang['iso'] . ' (' . count($uids) . ' textos)');
                $job = Tools::passwdGen(12, 'NO_NUMERIC');
                if (!@file_put_contents(JtCatalog::cacheDir() . 'job_' . $job . '.json', json_encode(['uids' => $uids, 'id_lang' => $lang['id'], 'batch' => $batch, 'sel' => $sel]))) {
                    throw new Exception('No se puede escribir en la carpeta de caché del módulo (' . JtCatalog::cacheDir() . '): revise los permisos.');
                }

                return ['job' => $job, 'total' => count($uids), 'chars' => $chars, 'batch' => $batch];

            case 'deepl_chunk':
                $job = preg_replace('/[^A-Za-z]/', '', (string) $this->v('job'));
                $file = JtCatalog::cacheDir() . 'job_' . $job . '.json';
                $j = $job !== '' && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
                if (!is_array($j)) {
                    throw new Exception('El trabajo de DeepL ya no existe (¿se limpió la caché?). Vuelva a pulsar «Traducir con DeepL lo que falta».');
                }
                $offset = max(0, (int) $this->v('offset'));
                $slice = array_slice($j['uids'], $offset, JtDeepl::CHUNK);
                $lang = $this->langOrFail($j['id_lang']);
                $c = JtCatalog::get();
                $groups = [];
                foreach ($slice as $uid) {
                    if (isset($c['entries'][$uid])) {
                        $e = $c['entries'][$uid];
                        $groups[JtStore::sourceLang($e)][$uid] = $e['o'];
                    }
                }
                $deepl = JtDeepl::fromConfig();
                $saved = 0;
                $errs = [];
                $sent = 0;
                foreach ($groups as $src => $texts) {
                    list($done, $errors, $chars) = $deepl->translate($texts, $lang['iso'], $src);
                    $sent += (int) $chars;
                    foreach ($errors as $uid => $why) {
                        $errs[] = '«' . Tools::substr($texts[$uid], 0, 80) . '»: ' . $why;
                    }
                    // no se guarda lo que DeepL deja igual que el original
                    foreach ($done as $uid => $t) {
                        if ($t === $texts[$uid]) {
                            unset($done[$uid]);
                        }
                    }
                    if ($done) {
                        list($n, $e2) = JtStore::saveMany($lang['id'], $done, (int) $j['batch']);
                        $saved += $n;
                        $errs = array_merge($errs, $e2);
                    }
                }
                $next = $offset + count($slice);
                $finished = $next >= count($j['uids']);
                if ($finished) {
                    @unlink($file);
                }

                return ['next' => $next, 'total' => count($j['uids']), 'saved' => $saved, 'errors' => $errs, 'chars' => $sent, 'finished' => $finished, 'batch' => (int) $j['batch']];

            case 'usage':
                $deepl = JtDeepl::fromConfig();

                return ['usage' => $deepl->hasKey() ? $deepl->usage() : null];

            case 'copy_parent':
                return ['notes' => JtStore::copyParent()];

            case 'rescan':
                foreach ((array) glob(JtCatalog::cacheDir() . 'pack_*.json') as $f) {
                    @unlink($f);
                }
                $c = JtCatalog::get(true);

                return ['built' => $c['built'], 'total' => count($c['entries']), 'sels' => JtStore::selections()];

            case 'import':
                $f = isset($_FILES['jt_csv']) ? $_FILES['jt_csv'] : null;
                if (!$f || empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) {
                    $code = $f && isset($f['error']) ? (int) $f['error'] : -1;
                    throw new Exception($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE ? 'El archivo es más grande de lo que permite el servidor (upload_max_filesize).' : 'No ha llegado ningún archivo.');
                }
                list($notes, $saved) = JtCsv::import($f['tmp_name'], (bool) $this->v('overwrite'), (string) $f['name']);

                return ['notes' => $notes, 'saved' => $saved, 'sels' => JtStore::selections()];

            case 'batches':
                return ['batches' => JtStore::batches()];

            case 'undo':
                return ['notes' => JtStore::undo((int) $this->v('id_batch'))];

            case 'clear_cache':
                JtStore::clearCache();

                return ['notes' => ['Caché de traducciones de PrestaShop borrada.']];

            case 'auto_status':
                return ['status' => JtAuto::status()];

            case 'auto_run':
                return ['run' => JtAuto::run(true)];

            case 'auto_manual':
                return ['list' => JtAuto::manualList((int) $this->v('id_lang'))];

            case 'auto_unlock':
                JtAuto::unlock((int) $this->v('id_lang'), (string) $this->v('key'));

                return [];
        }
        throw new Exception('Acción desconocida: ' . $action);
    }
}
