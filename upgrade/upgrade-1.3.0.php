<?php
/**
 * 1.3.0: actualizaciones desde el servidor de Josra (hooks del actualizador).
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_3_0($module)
{
    return $module->getUpdater()->registerHooks();
}
