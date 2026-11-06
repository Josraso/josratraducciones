<?php
/**
 * Josra Traducciones - cron de la traducción automática del catálogo (Plesk > Tareas programadas, cada 5 minutos):
 *   index.php?fc=module&module=josratraducciones&controller=cron&token=XXXX
 * (la URL exacta sale en la configuración del módulo)
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/JtCatalog.php';
require_once dirname(__FILE__) . '/../../classes/JtStore.php';
require_once dirname(__FILE__) . '/../../classes/JtDeepl.php';
require_once dirname(__FILE__) . '/../../classes/JtAuto.php';

class JosratraduccionesCronModuleFrontController extends ModuleFrontController
{
    public $ssl = false;

    public function init()
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            $this->ajax = true;
        }
        parent::init();
    }

    /** el cron funciona aunque la tienda esté en mantenimiento o el país esté restringido */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function initContent()
    {
        $this->runCron();
    }

    public function display()
    {
        $this->runCron();
    }

    private function runCron()
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        $token = (string) Configuration::get('JT_AUTO_TOKEN');
        if ($token === '' || !hash_equals($token, (string) Tools::getValue('token'))) {
            http_response_code(403);
            die('Token no válido.');
        }
        $r = JtAuto::run(false);
        $out = date('Y-m-d H:i:s') . ' traducidos ' . $r['translated'] . ', caracteres ' . $r['chars'] . ($r['more'] ? ', queda más para la próxima pasada' : '') . '.';
        if ($r['stop'] !== '') {
            $out .= ' ' . $r['stop'];
        }
        foreach (array_slice($r['notes'], 0, 20) as $n) {
            $out .= "\n- " . $n;
        }
        die($out . "\n");
    }
}
