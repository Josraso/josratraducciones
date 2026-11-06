{**
 * Josra Traducciones - pantalla principal
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 *}
<script type="text/javascript">var jtConfig = {$jt_json nofilter};</script>

<div id="jt-app" class="jt-app">
  <div class="panel">
    <div class="panel-heading"><i class="icon-globe"></i> Traducciones
      <span class="panel-heading-action">
        <a class="list-toolbar-btn jt-rescan" href="#" title="Volver a leer los textos (tras instalar o actualizar módulos o el tema)"><i class="process-icon-refresh"></i></a>
      </span>
    </div>

    <div class="jt-toolbar form-inline">
      <div class="form-group">
        <label>Qué traducir</label>
        <select class="form-control jt-sel">
          {assign var=jtgroup value=''}
          {foreach from=$jt_sels item=s}
            {if $s.g != $jtgroup}{if $jtgroup != ''}</optgroup>{/if}<optgroup label="{$s.g|escape:'html':'UTF-8'}">{assign var=jtgroup value=$s.g}{/if}
            <option value="{$s.v|escape:'html':'UTF-8'}">{$s.l|escape:'html':'UTF-8'} ({$s.n|intval})</option>
          {/foreach}
          {if $jtgroup != ''}</optgroup>{/if}
        </select>
      </div>
      <div class="form-group">
        <label>Idioma</label>
        <select class="form-control jt-lang">
          {foreach from=$jt_langs item=l}
            <option value="{$l.id|intval}" {if $l.id == $jt_default_lang}selected{/if}>{$l.name|escape:'html':'UTF-8'} ({$l.iso|escape:'html':'UTF-8'}){if !$l.active} — inactivo{/if}</option>
          {/foreach}
        </select>
      </div>
      <div class="form-group">
        <label>Ver</label>
        <select class="form-control jt-filter">
          <option value="all">Todos los textos</option>
          <option value="missing">Solo sin traducir</option>
          <option value="mine">Solo los traducidos por la tienda</option>
        </select>
      </div>
      <div class="form-group">
        <input type="text" class="form-control jt-q" placeholder="Buscar">
      </div>
      <button type="button" class="btn btn-default jt-search"><i class="icon-search"></i></button>
    </div>

    <p class="jt-help"></p>
    <div class="jt-stats"></div>

    <div class="jt-actions">
      <button type="button" class="btn btn-primary jt-save" disabled><i class="icon-save"></i> Guardar cambios <span class="jt-dirty"></span></button>
      <button type="button" class="btn btn-default jt-deepl" {if !$jt_has_key}disabled title="Ponga la clave de DeepL en la configuración (abajo)"{/if}><i class="icon-magic"></i> Traducir con DeepL lo que falta</button>
      <button type="button" class="btn btn-default jt-copyparent" style="display:none"><i class="icon-copy"></i> Copiar lo traducido en {$jt_themes.parent|escape:'html':'UTF-8'} <span class="jt-parentcount"></span></button>
      <span class="jt-usage"></span>
    </div>

    <div class="jt-progress" style="display:none">
      <div class="progress"><div class="progress-bar progress-bar-striped active" style="width:0%"></div></div>
      <div class="jt-progress-text"></div>
      <button type="button" class="btn btn-default btn-xs jt-stop">Parar</button>
    </div>

    <div class="jt-msg"></div>

    <div class="table-responsive">
      <table class="table jt-table">
        <thead><tr><th style="width:45%">Original</th><th>Traducción</th></tr></thead>
        <tbody><tr><td colspan="2" class="text-center text-muted">Cargando…</td></tr></tbody>
      </table>
    </div>
    <div class="jt-pager text-center"></div>
  </div>

  <div class="panel jt-auto">
    <div class="panel-heading"><i class="icon-refresh"></i> Catálogo traducido automáticamente
      <span class="panel-heading-action"><a class="list-toolbar-btn jt-auto-reload" href="#" title="Actualizar"><i class="process-icon-refresh"></i></a></span>
    </div>
    <div class="jt-auto-status"><p class="text-muted">Cargando…</p></div>
    <div class="jt-auto-actions">
      <button type="button" class="btn btn-default jt-auto-run" {if !$jt_has_key}disabled title="Ponga la clave de DeepL en la configuración (abajo)"{/if}><i class="icon-play"></i> Traducir ahora lo pendiente</button>
      <button type="button" class="btn btn-default jt-auto-stop" style="display:none"><i class="icon-stop"></i> Parar</button>
      <span class="jt-auto-progress text-muted"></span>
    </div>
    <div class="jt-auto-msg"></div>
    <div class="jt-auto-manual"></div>
  </div>

  <div class="panel">
    <div class="panel-heading"><i class="icon-exchange"></i> Exportar / importar CSV</div>
    <div class="row">
      <div class="col-lg-6">
        <h4>Exportar <span class="jt-selname"></span></h4>
        <p class="help-block">Salen <b>todos</b> sus textos con la traducción que tienen ahora (vacía si no tiene). Se edita la columna «traduccion» y se importa aquí o en otra tienda.</p>
        <div class="form-inline">
          <select class="form-control jt-exp-lang">
            <option value="cur">Solo el idioma elegido arriba</option>
            <option value="0">Todos los idiomas</option>
          </select>
          <button type="button" class="btn btn-default jt-export"><i class="icon-download"></i> Descargar CSV</button>
        </div>
      </div>
      <div class="col-lg-6">
        <h4>Importar</h4>
        <form class="jt-import-form" enctype="multipart/form-data">
          <div class="form-group"><input type="file" name="jt_csv" accept=".csv,text/csv,text/plain" class="form-control"></div>
          <div class="form-group">
            <label class="control-label">Sobrescribir lo que ya está traducido</label>
            <span class="switch prestashop-switch fixed-width-lg">
              <input type="radio" name="jt_overwrite" id="jt_ow_on" value="1"><label for="jt_ow_on">Sí</label>
              <input type="radio" name="jt_overwrite" id="jt_ow_off" value="0" checked="checked"><label for="jt_ow_off">No</label>
              <a class="slide-button btn"></a>
            </span>
            <p class="help-block">No: solo se rellena lo que está sin traducir. Sí: se pone lo del archivo en todo. Las filas con la traducción vacía no cambian nada. Se puede deshacer.</p>
          </div>
          <button type="submit" class="btn btn-default"><i class="icon-upload"></i> Importar</button>
        </form>
        <div class="jt-import-msg"></div>
      </div>
    </div>
  </div>

  <div class="panel">
    <div class="panel-heading"><i class="icon-time"></i> Cambios hechos
      <span class="panel-heading-action"><a class="list-toolbar-btn jt-batches-reload" href="#" title="Actualizar"><i class="process-icon-refresh"></i></a></span>
    </div>
    <table class="table jt-batches">
      <thead><tr><th>N.º</th><th>Fecha</th><th>Qué</th><th>De</th><th>Idioma</th><th class="text-right">Cambios</th><th></th></tr></thead>
      <tbody><tr><td colspan="7" class="text-muted">Cargando…</td></tr></tbody>
    </table>
    <p class="help-block">«Deshacer» deja cada texto como estaba antes. Si un texto se volvió a cambiar después, ese no se toca.</p>
  </div>
</div>
