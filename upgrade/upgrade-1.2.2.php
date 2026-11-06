<?php
/**
 * 1.2.2: tablas y claves de la traducción automática si faltan, y «section» de los lotes a 80 caracteres.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_2_2($module)
{
    if (!$module->installDb()) {
        return false;
    }
    $module->setDefaults();

    return true;
}
