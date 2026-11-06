/**
 * Josra Traducciones - pantalla del back-office
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
(function ($) {
  'use strict';

  $(function () {
    var cfg = window.jtConfig;
    var $app = $('#jt-app');
    if (!cfg || !$app.length) {
      return;
    }
    var state = { page: 1, rows: {}, dirty: {}, stop: false, busy: false };
    var STORE = 'jt_sel';

    function esc(s) {
      return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
      });
    }
    function num(n) {
      return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    }
    function params(action, data) {
      var d = { jt_ajax: 1, jt_action: action };
      $.each(data || {}, function (k, v) { d['jt_' + k] = v; });
      return d;
    }
    function call(action, data) {
      return $.ajax({ url: cfg.url, type: 'POST', dataType: 'json', data: params(action, data) }).then(function (r) {
        if (!r || !r.ok) {
          return $.Deferred().reject(r && r.error ? r.error : 'Respuesta no válida del servidor.').promise();
        }
        return r;
      }, function (xhr) {
        var t = xhr && xhr.responseText ? $('<div>').html(xhr.responseText).text().replace(/\s+/g, ' ').substring(0, 300) : '';
        return $.Deferred().reject('Error ' + (xhr ? xhr.status : '') + ' del servidor' + (t ? ': ' + t : ' (sin respuesta; mire el log de PHP).')).promise();
      });
    }
    function msg($where, type, lines) {
      if (!lines || !lines.length) {
        $where.empty();
        return;
      }
      if (typeof lines === 'string') {
        lines = [lines];
      }
      var html = lines.length === 1 ? esc(lines[0]) : '<ul>' + $.map(lines, function (l) { return '<li>' + esc(l) + '</li>'; }).join('') + '</ul>';
      $where.html('<div class="alert alert-' + type + '">' + html + '</div>');
    }
    function sel() {
      return $app.find('.jt-sel').val();
    }
    function selLabel() {
      return $app.find('.jt-sel option:selected').text().replace(/\s*\(\d+\)$/, '');
    }
    function lang() {
      return parseInt($app.find('.jt-lang').val(), 10);
    }
    function langObj() {
      var id = lang();
      for (var i = 0; i < cfg.langs.length; i++) {
        if (cfg.langs[i].id === id) {
          return cfg.langs[i];
        }
      }
      return null;
    }
    function filters() {
      return { sel: sel(), id_lang: lang(), filter: $app.find('.jt-filter').val(), q: $app.find('.jt-q').val(), page: state.page };
    }
    function dirtyCount() {
      return Object.keys(state.dirty).length;
    }
    function refreshDirty() {
      var n = dirtyCount();
      $app.find('.jt-save').prop('disabled', n === 0);
      $app.find('.jt-dirty').text(n ? '(' + n + ')' : '');
    }
    function confirmLoseChanges() {
      return dirtyCount() === 0 || window.confirm('Hay ' + dirtyCount() + ' cambio(s) sin guardar. ¿Seguir sin guardarlos?');
    }
    function fillSels(list) {
      var cur = sel();
      var html = '';
      var group = '';
      $.each(list, function (i, s) {
        if (s.g !== group) {
          html += (group ? '</optgroup>' : '') + '<optgroup label="' + esc(s.g) + '">';
          group = s.g;
        }
        html += '<option value="' + esc(s.v) + '">' + esc(s.l) + ' (' + s.n + ')</option>';
      });
      $app.find('.jt-sel').html(html + (group ? '</optgroup>' : '')).val(cur);
    }

    /* ---------------- qué se traduce ---------------- */

    function showHelp() {
      var s = sel();
      var h = '';
      if (s === 'theme') {
        h = 'Textos de la tienda y del tema. Se guardan ' + (cfg.scope === 'all' ? 'para <b>todos los temas</b>' : 'en el tema <b>' + esc(cfg.themes.active) + '</b>') + ', que es lo que carga PrestaShop.';
        if (cfg.themes.parent) {
          h += ' Lo traducido en el tema padre (' + esc(cfg.themes.parent) + ') no se ve: use «Copiar lo traducido en ' + esc(cfg.themes.parent) + '».';
        }
      } else if (s === 'mail') {
        h = 'Textos de los correos. Después de cambiarlos, regenere las plantillas en Diseño &gt; Tema de correo electrónico &gt; Generar correos (cada idioma); si no, los correos salen con el texto anterior.';
      } else if (s === 'admin') {
        h = 'Textos del back-office.';
      } else {
        h = 'Todos los textos del módulo, de su código, sus plantillas y las del tema. Si actualiza el módulo, expórtelo antes a CSV por si se pierde algo.';
      }
      $app.find('.jt-help').html(h);
      $app.find('.jt-copyparent').toggle(s === 'theme' && !!cfg.themes.parent);
      $app.find('.jt-selname').text(selLabel());
    }

    /* ---------------- listado ---------------- */

    function renderRow(r) {
      var changed = state.dirty[r.uid] !== undefined;
      var val = changed ? state.dirty[r.uid] : (r.missing ? '' : r.cur);
      var h = '<tr data-uid="' + esc(r.uid) + '" class="' + (r.missing ? 'jt-missing' : '') + (changed ? ' jt-changed' : '') + '">';
      h += '<td><div class="jt-orig">' + esc(r.o) + '</div></td>';
      h += '<td><textarea rows="' + Math.min(6, Math.max(1, Math.ceil(r.o.length / 70))) + '">' + esc(val) + '</textarea>';
      if (r.parent !== null && r.parent !== undefined) {
        h += '<div class="jt-parent">En ' + esc(cfg.themes.parent) + ': «' + esc(r.parent) + '» <a class="jt-useparent">usar</a></div>';
      }
      h += '<div class="jt-rowbtns">';
      if (cfg.hasKey) {
        h += '<a class="jt-one">DeepL</a>';
      }
      h += '<a class="jt-copyorig">Copiar original</a>';
      if (r.mine) {
        h += '<a class="jt-clear" title="Quitar lo guardado por la tienda (vuelve a la traducción de PrestaShop o al original)">Quitar</a>';
      }
      h += '<span class="jt-from">' + (r.missing ? 'sin traducir' : esc(r.from)) + '</span>';
      h += '</div></td>';
      return h + '</tr>';
    }

    function load() {
      var $tb = $app.find('.jt-table tbody');
      $tb.html('<tr><td colspan="2" class="text-center text-muted"><i class="icon-refresh icon-spin"></i> Cargando…</td></tr>');
      var f = filters();
      try { window.localStorage.setItem(STORE, f.sel); } catch (e) {}
      showHelp();
      return call('list', f).then(function (r) {
        state.rows = {};
        if (!r.rows.length) {
          $tb.html('<tr><td colspan="2" class="text-center text-muted">' + (f.filter === 'missing' ? 'No falta nada por traducir.' : 'No hay textos con este filtro.') + '</td></tr>');
        } else {
          $tb.html($.map(r.rows, function (row) { state.rows[row.uid] = row; return renderRow(row); }).join(''));
        }
        var s = r.stats;
        var lo = langObj();
        var html = '<b>' + num(s.total) + '</b> textos · <b>' + num(s.done) + '</b> traducidos · <b>' + num(s.missing) + '</b> sin traducir';
        if (s.missing) {
          html += ' (' + num(s.chars_missing) + ' caracteres)';
        }
        if (f.sel === 'theme' && s.parent) {
          html += ' · <b>' + num(s.parent) + '</b> traducidos solo en ' + esc(cfg.themes.parent);
        }
        if (f.sel.indexOf('m:') === 0 && r.src_lang !== 'en') {
          html += ' · escrito en «' + esc(r.src_lang) + '»';
        }
        if (lo && !lo.deepl) {
          html += ' · <span class="text-warning">DeepL no tiene código para «' + esc(lo.iso) + '»</span>';
        }
        $app.find('.jt-stats').html(html);
        if (f.sel === 'theme') {
          $app.find('.jt-parentcount').text(r.parent_count ? '(' + num(r.parent_count) + ')' : '');
          $app.find('.jt-copyparent').prop('disabled', !r.parent_count);
        }
        var p = '';
        if (r.pages > 1) {
          p += '<button type="button" class="btn btn-default btn-sm" data-page="' + (r.page - 1) + '"' + (r.page <= 1 ? ' disabled' : '') + '>&laquo;</button>';
          p += ' Página ' + r.page + ' de ' + r.pages + ' (' + num(r.found) + ') ';
          p += '<button type="button" class="btn btn-default btn-sm" data-page="' + (r.page + 1) + '"' + (r.page >= r.pages ? ' disabled' : '') + '>&raquo;</button>';
        }
        $app.find('.jt-pager').html(p);
        refreshDirty();
      }, function (err) {
        $tb.html('<tr><td colspan="2"></td></tr>');
        msg($tb.find('td'), 'danger', 'No se pudo cargar: ' + err);
      });
    }

    function reload() {
      if (!confirmLoseChanges()) {
        return false;
      }
      state.page = 1;
      state.dirty = {};
      msg($app.find('.jt-msg'));
      load();
      return true;
    }

    $app.on('click', '.jt-pager [data-page]', function () {
      state.page = parseInt($(this).data('page'), 10);
      load();
      $('html, body').animate({ scrollTop: $app.find('.jt-table').offset().top - 120 }, 150);
    });
    $app.on('click', '.jt-search', reload);
    $app.on('keydown', '.jt-q', function (e) {
      if (e.keyCode === 13) {
        e.preventDefault();
        reload();
      }
    });
    var prevSel = null;
    $app.on('focus', '.jt-sel', function () { prevSel = $(this).val(); });
    $app.on('change', '.jt-sel, .jt-lang, .jt-filter', function () {
      if (!reload() && $(this).hasClass('jt-sel') && prevSel !== null) {
        $(this).val(prevSel);
      }
    });

    /* ---------------- edición ---------------- */

    function setValue($tr, v) {
      $tr.find('textarea').val(v).trigger('input');
    }
    $app.on('input', '.jt-table textarea', function () {
      var $tr = $(this).closest('tr');
      var uid = $tr.attr('data-uid');
      var r = state.rows[uid];
      var orig = r.missing ? '' : r.cur;
      var v = $(this).val();
      if (v === orig) {
        delete state.dirty[uid];
        $tr.removeClass('jt-changed');
      } else {
        state.dirty[uid] = v;
        $tr.addClass('jt-changed');
      }
      refreshDirty();
    });
    $app.on('click', '.jt-copyorig', function () {
      var $tr = $(this).closest('tr');
      setValue($tr, state.rows[$tr.attr('data-uid')].o);
    });
    $app.on('click', '.jt-useparent', function () {
      var $tr = $(this).closest('tr');
      setValue($tr, state.rows[$tr.attr('data-uid')].parent);
    });
    $app.on('click', '.jt-clear', function () {
      var $tr = $(this).closest('tr');
      var uid = $tr.attr('data-uid');
      $tr.find('textarea').val('');
      state.dirty[uid] = '';
      $tr.addClass('jt-changed');
      refreshDirty();
    });
    $app.on('click', '.jt-one', function () {
      var $a = $(this);
      var $tr = $a.closest('tr');
      $a.text('traduciendo…');
      call('deepl_one', { uid: $tr.attr('data-uid'), id_lang: lang() }).then(function (r) {
        setValue($tr, r.text);
        $a.text('DeepL');
      }, function (err) {
        $a.text('DeepL');
        window.alert('DeepL: ' + err);
      });
    });

    $app.on('click', '.jt-save', function () {
      var $b = $(this);
      if (!dirtyCount()) {
        return;
      }
      $b.prop('disabled', true);
      call('save', { sel: sel(), id_lang: lang(), items: JSON.stringify(state.dirty) }).then(function (r) {
        state.dirty = {};
        load();
        loadBatches();
        msg($app.find('.jt-msg'), r.errors.length ? 'warning' : 'success', ['Guardados ' + r.saved + ' cambio(s) (lote n.º ' + r.batch + ', se puede deshacer).'].concat(r.errors));
      }, function (err) {
        $b.prop('disabled', false);
        msg($app.find('.jt-msg'), 'danger', 'No se ha guardado: ' + err);
      });
    });

    /* ---------------- DeepL en bloque ---------------- */

    function progress(done, total, text) {
      var pc = total ? Math.round(done * 100 / total) : 0;
      $app.find('.jt-progress').show().find('.progress-bar').css('width', pc + '%').text(pc + '%');
      $app.find('.jt-progress-text').text(text);
    }
    function showUsage() {
      if (!cfg.hasKey) {
        $app.find('.jt-usage').text('Sin clave de DeepL (se pone abajo, en Configuración).');
        return;
      }
      call('usage').then(function (r) {
        if (r.usage) {
          $app.find('.jt-usage').text('DeepL este mes: ' + num(r.usage.count) + ' de ' + num(r.usage.limit) + ' caracteres.');
        }
      }, function (err) {
        $app.find('.jt-usage').text('DeepL: ' + err);
      });
    }

    $app.on('click', '.jt-deepl', function () {
      if (state.busy || !confirmLoseChanges()) {
        return;
      }
      var f = filters();
      var lo = langObj();
      call('deepl_start', f).then(function (r) {
        if (!r.total) {
          msg($app.find('.jt-msg'), 'info', 'No falta nada por traducir en ' + selLabel() + '.');
          return;
        }
        var q = 'Traducir con DeepL ' + num(r.total) + ' texto(s) de ' + selLabel() + ' al ' + (lo ? lo.name : '') + ' (unos ' + num(r.chars) + ' caracteres).';
        if (r.usage) {
          q += '\nDeepL este mes: ' + num(r.usage.count) + ' de ' + num(r.usage.limit) + ' usados.';
          if (r.usage.limit && r.usage.limit - r.usage.count < r.chars) {
            q += '\nNo llega para todo: se traduce hasta que se gaste y lo hecho queda guardado.';
          }
        }
        q += '\nSe guarda directamente y se puede deshacer. ¿Seguir?';
        if (!window.confirm(q)) {
          return;
        }
        return call('deepl_start', $.extend({ go: 1 }, f)).then(function (j) {
          state.dirty = {};
          runJob(j.job, 0, j.total, { saved: 0, errors: [], chars: 0, batch: j.batch });
        });
      }).fail(function (err) {
        msg($app.find('.jt-msg'), 'danger', 'DeepL: ' + err);
      });
    });

    function runJob(job, offset, total, acc) {
      state.busy = true;
      state.stop = false;
      progress(offset, total, 'Traduciendo ' + num(offset) + ' de ' + num(total) + '… guardados ' + num(acc.saved));
      call('deepl_chunk', { job: job, offset: offset }).then(function (r) {
        acc.saved += r.saved;
        acc.chars += r.chars;
        acc.errors = acc.errors.concat(r.errors);
        if (r.finished || state.stop) {
          endJob(acc, r.finished ? '' : 'Parado a mano en ' + num(r.next) + ' de ' + num(total) + '.');
          return;
        }
        runJob(job, r.next, total, acc);
      }, function (err) {
        endJob(acc, 'Se ha parado: ' + err);
      });
    }
    function endJob(acc, why) {
      state.busy = false;
      $app.find('.jt-progress').hide();
      var lines = ['DeepL: guardadas ' + num(acc.saved) + ' traducciones (lote n.º ' + acc.batch + ', se puede deshacer).'];
      if (why) {
        lines.push(why);
      }
      if (acc.errors.length) {
        lines.push(acc.errors.length + ' sin guardar (revíselos a mano):');
        lines = lines.concat(acc.errors.slice(0, 30));
      }
      load();
      loadBatches();
      showUsage();
      msg($app.find('.jt-msg'), why || acc.errors.length ? 'warning' : 'success', lines);
    }
    $app.on('click', '.jt-stop', function () {
      state.stop = true;
      $app.find('.jt-progress-text').text('Parando al acabar este bloque…');
    });

    /* ---------------- tema padre ---------------- */

    $app.on('click', '.jt-copyparent', function () {
      if (!window.confirm('Copiar al tema «' + cfg.themes.active + '» lo traducido en «' + cfg.themes.parent + '» que aún no tiene (todos los idiomas). Lo que ya tenga no se toca. Se puede deshacer. ¿Seguir?')) {
        return;
      }
      call('copy_parent').then(function (r) {
        msg($app.find('.jt-msg'), 'success', r.notes);
        load();
        loadBatches();
      }, function (err) {
        msg($app.find('.jt-msg'), 'danger', err);
      });
    });

    /* ---------------- releer textos ---------------- */

    $app.on('click', '.jt-rescan', function (e) {
      e.preventDefault();
      msg($app.find('.jt-msg'), 'info', 'Leyendo otra vez los textos del tema y de los módulos…');
      call('rescan').then(function (r) {
        fillSels(r.sels);
        msg($app.find('.jt-msg'), 'success', 'Leídos ' + num(r.total) + ' textos (' + r.built + ').');
        load();
      }, function (err) {
        msg($app.find('.jt-msg'), 'danger', err);
      });
    });

    /* ---------------- exportar / importar ---------------- */

    $app.on('click', '.jt-export', function () {
      var l = $app.find('.jt-exp-lang').val() === 'cur' ? lang() : 0;
      window.location.href = cfg.url + '&' + $.param(params('export', { sel: sel(), id_lang: l }));
    });

    $app.on('submit', '.jt-import-form', function (e) {
      e.preventDefault();
      var form = this;
      var $m = $app.find('.jt-import-msg');
      if (!form.jt_csv.files || !form.jt_csv.files.length) {
        msg($m, 'warning', 'Elija primero el archivo CSV.');
        return;
      }
      var fd = new FormData(form);
      fd.append('jt_ajax', 1);
      fd.append('jt_action', 'import');
      msg($m, 'info', 'Importando…');
      $.ajax({ url: cfg.url, type: 'POST', data: fd, processData: false, contentType: false, dataType: 'json' }).then(function (r) {
        if (!r || !r.ok) {
          msg($m, 'danger', 'No se ha importado: ' + (r && r.error ? r.error : 'respuesta no válida.'));
          return;
        }
        msg($m, r.saved ? 'success' : 'warning', r.notes);
        form.jt_csv.value = '';
        if (r.sels) {
          fillSels(r.sels);
        }
        state.dirty = {};
        load();
        loadBatches();
      }, function (xhr) {
        msg($m, 'danger', 'Error ' + xhr.status + ' del servidor al importar.');
      });
    });

    /* ---------------- lotes ---------------- */

    var kinds = { edit: 'A mano', deepl: 'DeepL', import: 'Importar CSV', copy: 'Copiar tema padre' };
    function loadBatches() {
      var $tb = $app.find('.jt-batches tbody');
      call('batches').then(function (r) {
        if (!r.batches.length) {
          $tb.html('<tr><td colspan="7" class="text-muted">Todavía no se ha cambiado nada desde este módulo.</td></tr>');
          return;
        }
        $tb.html($.map(r.batches, function (b) {
          return '<tr class="' + (b.undone ? 'jt-undone' : '') + '"><td>' + b.id + '</td><td>' + esc(b.date) + '</td><td>' + esc(kinds[b.kind] || b.kind) + ' <span class="text-muted">' + esc(b.label) + '</span></td><td>' + esc(b.section) + '</td><td>' + esc(b.lang || 'todos') + '</td><td class="text-right">' + num(b.rows) + '</td><td class="text-right">'
            + (b.undone ? '<span class="text-muted">deshecho el ' + esc(b.undone) + '</span>' : (b.rows ? '<button type="button" class="btn btn-default btn-xs jt-undo" data-id="' + b.id + '"><i class="icon-undo"></i> Deshacer</button>' : '')) + '</td></tr>';
        }).join(''));
      }, function (err) {
        $tb.html('<tr><td colspan="7" class="text-danger">' + esc(err) + '</td></tr>');
      });
    }
    $app.on('click', '.jt-batches-reload', function (e) {
      e.preventDefault();
      loadBatches();
    });
    $app.on('click', '.jt-undo', function () {
      var id = $(this).data('id');
      if (!window.confirm('¿Deshacer el lote n.º ' + id + '? Cada texto vuelve a como estaba antes.')) {
        return;
      }
      call('undo', { id_batch: id }).then(function (r) {
        msg($app.find('.jt-msg'), 'success', r.notes);
        loadBatches();
        state.dirty = {};
        load();
        $('html, body').animate({ scrollTop: $app.offset().top - 80 }, 200);
      }, function (err) {
        msg($app.find('.jt-msg'), 'danger', 'No se ha deshecho: ' + err);
      });
    });

    /* ---------------- catálogo automático ---------------- */

    var auto = { stop: false, busy: false };
    var groupNames = { product: 'productos', category: 'categorías', feature: 'características', attribute: 'atributos', manufacturer: 'fabricantes', cms: 'páginas CMS' };

    function loadAuto() {
      var $s = $app.find('.jt-auto-status');
      return call('auto_status').then(function (r) {
        var st = r.status;
        if (!st.ok || !st.targets.length) {
          $s.html('<div class="alert alert-info">Elija el idioma de origen y a qué idiomas traducir en «Traducción automática del catálogo» (abajo).</div>');
          return;
        }
        var h = '<p>' + (cfg.auto ? '<span class="label label-success">Activada</span> El cron traduce solo lo que entra nuevo o cambia.' : '<span class="label label-default">Desactivada</span> No se traduce nada solo; puede hacerlo con el botón o activarla abajo.') + '</p>';
        h += '<table class="table"><thead><tr><th>Idioma</th><th>Pendiente</th><th class="text-right">Traducidos</th><th class="text-right">Retocados a mano</th></tr></thead><tbody>';
        $.each(st.targets, function (i, t) {
          var parts = [];
          $.each(t.groups, function (g, n) { if (n) { parts.push(num(n) + ' ' + (groupNames[g] || g)); } });
          var pend = t.pending ? '<b>' + num(t.pending) + '</b> textos, ' + num(t.chars) + ' caracteres<br><span class="text-muted">' + esc(parts.join(' · ')) + '</span>' : '<span class="text-success">Todo traducido</span>';
          if (t.chars > 500000) {
            pend += '<br><span class="text-warning">Con DeepL Free (500.000 al mes) son unos ' + Math.ceil(t.chars / 500000) + ' meses; con Pro, horas.</span>';
          }
          if (!t.deepl) {
            pend += '<br><span class="text-danger">DeepL no tiene código para este idioma.</span>';
          }
          h += '<tr><td>' + esc(t.name) + '</td><td>' + pend + '</td><td class="text-right">' + num(t.done) + '</td><td class="text-right">' + num(t.manual)
            + (t.manual ? ' <a href="#" class="jt-auto-showmanual" data-lang="' + t.id + '">ver</a>' : '') + '</td></tr>';
        });
        h += '</tbody></table>';
        var info = ['Este mes la traducción automática ha enviado ' + num(st.month) + ' caracteres a DeepL.'];
        if (st.paused) {
          info.push('Parada: DeepL no tiene cupo este mes; sigue sola el ' + st.paused.substring(0, 10) + '.');
        }
        if (st.last && st.last.date) {
          info.push('Última pasada: ' + st.last.date + ', ' + num(st.last.translated) + ' textos' + (st.last.stop ? ' — ' + st.last.stop : '') + '.');
        }
        h += '<p class="text-muted">' + $.map(info, esc).join('<br>') + '</p>';
        $s.html(h);
      }, function (err) {
        $s.html('<div class="alert alert-danger">' + esc(err) + '</div>');
      });
    }

    function autoStep(acc) {
      auto.busy = true;
      $app.find('.jt-auto-run').prop('disabled', true);
      $app.find('.jt-auto-stop').show();
      $app.find('.jt-auto-progress').text('Traduciendo… ' + num(acc.n) + ' textos, ' + num(acc.c) + ' caracteres');
      call('auto_run').then(function (r) {
        var x = r.run;
        acc.n += x.translated;
        acc.c += x.chars;
        acc.notes = acc.notes.concat(x.notes);
        if (x.more && !x.stop && !auto.stop) {
          autoStep(acc);
          return;
        }
        autoEnd(acc, x.stop || (auto.stop ? 'Parado a mano.' : ''));
      }, function (err) {
        autoEnd(acc, err);
      });
    }
    function autoEnd(acc, why) {
      auto.busy = false;
      auto.stop = false;
      $app.find('.jt-auto-run').prop('disabled', !cfg.hasKey);
      $app.find('.jt-auto-stop').hide();
      $app.find('.jt-auto-progress').text('');
      var lines = ['Traducidos ' + num(acc.n) + ' textos (' + num(acc.c) + ' caracteres).'];
      if (why) {
        lines.push(why);
      }
      if (acc.notes.length) {
        lines = lines.concat(acc.notes.slice(0, 30));
      }
      msg($app.find('.jt-auto-msg'), why ? 'warning' : 'success', lines);
      loadAuto();
      showUsage();
    }
    $app.on('click', '.jt-auto-run', function () {
      if (!auto.busy) {
        msg($app.find('.jt-auto-msg'));
        autoStep({ n: 0, c: 0, notes: [] });
      }
    });
    $app.on('click', '.jt-auto-stop', function () {
      auto.stop = true;
      $app.find('.jt-auto-progress').text('Parando al acabar este bloque…');
    });
    $app.on('click', '.jt-auto-reload', function (e) {
      e.preventDefault();
      loadAuto();
    });
    $app.on('click', '.jt-auto-showmanual', function (e) {
      e.preventDefault();
      var idLang = $(this).data('lang');
      var $m = $app.find('.jt-auto-manual');
      $m.html('<p class="text-muted">Cargando…</p>');
      call('auto_manual', { id_lang: idLang }).then(function (r) {
        if (!r.list.length) {
          $m.empty();
          return;
        }
        var h = '<h4>Retocados a mano (no se vuelven a traducir)</h4><table class="table"><thead><tr><th>Qué</th><th>Nombre</th><th>Campo</th><th>Desde</th><th></th></tr></thead><tbody>';
        $.each(r.list, function (i, x) {
          h += '<tr><td>' + esc(x.what) + '</td><td>' + esc(x.label) + '</td><td>' + esc(x.field) + '</td><td>' + esc(x.date) + '</td><td class="text-right"><button type="button" class="btn btn-default btn-xs jt-auto-unlock" data-lang="' + idLang + '" data-key="' + esc(x.key) + '" title="Se pierde el retoque: se vuelve a traducir del original">Volver a traducir</button></td></tr>';
        });
        $m.html(h + '</tbody></table>');
      }, function (err) {
        msg($m, 'danger', err);
      });
    });
    $app.on('click', '.jt-auto-unlock', function () {
      var $b = $(this);
      if (!window.confirm('Se perderá lo retocado a mano y se volverá a traducir del original. ¿Seguir?')) {
        return;
      }
      call('auto_unlock', { id_lang: $b.data('lang'), key: $b.attr('data-key') }).then(function () {
        $b.closest('tr').remove();
        loadAuto();
      }, function (err) {
        window.alert(err);
      });
    });

    window.addEventListener('beforeunload', function (e) {
      if (dirtyCount() || state.busy || auto.busy) {
        e.preventDefault();
        e.returnValue = '';
      }
    });

    try {
      var saved = window.localStorage.getItem(STORE);
      if (saved && $app.find('.jt-sel option[value="' + saved.replace(/"/g, '') + '"]').length) {
        $app.find('.jt-sel').val(saved);
      }
    } catch (e) {}
    load();
    loadBatches();
    showUsage();
    loadAuto();
  });
})(jQuery);
