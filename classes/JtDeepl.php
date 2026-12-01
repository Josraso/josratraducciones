<?php
/**
 * Josra Traducciones - traducir con la API de DeepL (Free o Pro).
 *
 * - La clave Free termina en «:fx» y va a api-free.deepl.com; la Pro a api.deepl.com. La clave va en la cabecera
 *   «Authorization: DeepL-Auth-Key …».
 * - Los huecos de PrestaShop (%s, %1$s, %count%, {name}, [1]…[/1], etiquetas HTML, «|» de los plurales, saltos de línea)
 *   y las palabras de «No traducir» se cambian por <x i="n"/> y DeepL no los toca (tag_handling=xml, ignore_tags=x).
 *   Si en la respuesta falta alguno, ese texto no se guarda y se avisa.
 * - Lo traducido se guarda en jt_cache para no volver a gastar caracteres con el mismo texto.
 *
 * @author    Josra
 * @copyright Josra
 * @license   Uso privado
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class JtDeepl
{
    /** textos por petición */
    const CHUNK = 40;

    /** idiomas de destino de DeepL (iso de PrestaShop → código de DeepL) */
    public static $targets = [
        'ar' => 'AR', 'bg' => 'BG', 'cs' => 'CS', 'da' => 'DA', 'de' => 'DE', 'el' => 'EL', 'gb' => 'EN-GB', 'en' => 'EN-GB',
        'es' => 'ES', 'mx' => 'ES', 'ag' => 'ES', 'cb' => 'ES', 'et' => 'ET', 'fi' => 'FI', 'fr' => 'FR', 'qc' => 'FR', 'hu' => 'HU', 'id' => 'ID',
        'it' => 'IT', 'ja' => 'JA', 'ko' => 'KO', 'lt' => 'LT', 'lv' => 'LV', 'nb' => 'NB', 'no' => 'NB', 'nl' => 'NL', 'pl' => 'PL',
        'pt' => 'PT-PT', 'br' => 'PT-BR', 'ro' => 'RO', 'ru' => 'RU', 'sk' => 'SK', 'sl' => 'SL', 'si' => 'SL', 'sv' => 'SV', 'tr' => 'TR',
        'uk' => 'UK', 'ua' => 'UK', 'zh' => 'ZH', 'tw' => 'ZH',
    ];

    /** idiomas en los que DeepL distingue tú / usted */
    public static $formal = ['DE', 'FR', 'IT', 'ES', 'NL', 'PL', 'PT-PT', 'PT-BR', 'JA', 'RU'];

    protected $key;

    /** código HTTP de la última respuesta (456 = sin cupo este mes, 429 = esperar) */
    public $lastCode = 0;

    public function __construct($key)
    {
        $this->key = trim((string) $key);
    }

    public static function fromConfig()
    {
        return new self((string) Configuration::get('JT_DEEPL_KEY'));
    }

    public function hasKey()
    {
        return $this->key !== '';
    }

    protected function base()
    {
        return substr($this->key, -3) === ':fx' ? 'https://api-free.deepl.com/v2/' : 'https://api.deepl.com/v2/';
    }

    /** código de DeepL para un idioma de la tienda (lo elegido en la configuración o el de la tabla) */
    public static function targetFor($iso)
    {
        $map = json_decode((string) Configuration::get('JT_LANGMAP'), true);
        if (is_array($map) && !empty($map[$iso])) {
            return Tools::strtoupper($map[$iso]);
        }

        return isset(self::$targets[$iso]) ? self::$targets[$iso] : '';
    }

    /**
     * Código de idioma de origen para DeepL. DeepL solo acepta el idioma base como origen (EN, ES, PT…, nunca
     * EN-GB o PT-BR): con el iso de un idioma regional de la tienda (gb, mx, br…) respondía «400».
     * '' = que lo detecte DeepL.
     */
    public static function sourceCode($iso)
    {
        $iso = Tools::strtolower(trim((string) $iso));
        if ($iso === '') {
            return '';
        }
        $t = self::targetFor($iso);
        if ($t === '') {
            return '';
        }
        $p = explode('-', $t);

        return $p[0];
    }

    /** ¿dos iso de la tienda son el mismo idioma para DeepL? (en/gb, es/mx, pt/br…) */
    public static function sameLang($a, $b)
    {
        $a = Tools::strtolower((string) $a);
        $b = Tools::strtolower((string) $b);
        if ($a === $b) {
            return true;
        }
        $ca = self::sourceCode($a);

        return $ca !== '' && $ca === self::sourceCode($b);
    }

    /* ------------------------------------------------------------------ */
    /*  Llamadas                                                           */
    /* ------------------------------------------------------------------ */

    protected function call($path, $payload = null)
    {
        if (!$this->hasKey()) {
            throw new Exception('Falta la clave de la API de DeepL (configuración del módulo).');
        }
        if (!function_exists('curl_init')) {
            throw new Exception('El servidor no tiene la extensión curl de PHP, necesaria para llamar a DeepL.');
        }
        $ch = curl_init($this->base() . $path);
        $headers = ['Authorization: DeepL-Auth-Key ' . $this->key, 'User-Agent: josratraducciones/1.0'];
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        }
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 90, CURLOPT_CONNECTTIMEOUT => 15]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new Exception('No se pudo conectar con DeepL: ' . $err);
        }
        $this->lastCode = $code;
        $j = json_decode((string) $body, true);
        if ($code >= 200 && $code < 300) {
            return is_array($j) ? $j : [];
        }
        $msg = is_array($j) && !empty($j['message']) ? $j['message'] : Tools::substr(strip_tags((string) $body), 0, 200);
        switch ($code) {
            case 403:
                throw new Exception('DeepL rechaza la clave (403): revise que esté bien copiada y que sea de la API, no de DeepL Pro para la web. ' . $msg);
            case 456:
                throw new Exception('Se ha gastado el límite de caracteres de este mes de DeepL (456). Lo que ya se tradujo está guardado.');
            case 429:
                throw new Exception('DeepL pide esperar: demasiadas peticiones seguidas (429). Vuelva a intentarlo en un minuto.');
            case 400:
                throw new Exception('DeepL no acepta la petición (400): ' . $msg);
            default:
                throw new Exception('DeepL ha respondido con un error ' . $code . ': ' . $msg);
        }
    }

    /** @return array ['count' => usados, 'limit' => límite] */
    public function usage()
    {
        $u = $this->call('usage');

        return ['count' => isset($u['character_count']) ? (int) $u['character_count'] : 0, 'limit' => isset($u['character_limit']) ? (int) $u['character_limit'] : 0];
    }

    /* ------------------------------------------------------------------ */
    /*  Proteger huecos                                                    */
    /* ------------------------------------------------------------------ */

    protected static function noTranslate()
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) Configuration::get('JT_NOTRANS')) as $l) {
            $l = trim($l);
            if ($l !== '') {
                $out[] = $l;
            }
        }
        usort($out, function ($a, $b) { return Tools::strlen($b) - Tools::strlen($a); });

        return $out;
    }

    /** «iso | original | traducción» por línea → [original => traducción] para ese idioma */
    protected static function forced($iso)
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) Configuration::get('JT_FORCED')) as $l) {
            $p = array_map('trim', explode('|', $l));
            if (count($p) === 3 && Tools::strtolower($p[0]) === $iso && $p[1] !== '') {
                $out[$p[1]] = $p[2];
            }
        }
        uksort($out, function ($a, $b) { return Tools::strlen($b) - Tools::strlen($a); });

        return $out;
    }

    /**
     * @return array [texto para DeepL (XML), [n => texto original del hueco]]
     */
    public static function protect($text, $iso)
    {
        $map = [];
        $n = 0;
        $out = '';
        // 1. «traducir siempre así» y «no traducir»: se marcan antes que el resto
        $terms = [];
        foreach (self::forced($iso) as $from => $to) {
            $terms[$from] = $to;
        }
        foreach (self::noTranslate() as $w) {
            if (!isset($terms[$w])) {
                $terms[$w] = $w;
            }
        }
        $pattern = '/%[A-Za-z_][A-Za-z0-9_.-]*%|%(?:\d+\$)?[-+ 0#]*\d*(?:\.\d+)?[bcdeEfFgGosuxX]|\{[A-Za-z_][A-Za-z0-9_.-]*\}|\[\/?\d+\]|<[^<>]+>|&[a-zA-Z]+;|&#\d+;|\\\\n|\r\n|\n|\|/';
        $pos = 0;
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) {
                $chunk = substr($text, $pos, $hit[1] - $pos);
                $out .= self::protectTerms($chunk, $terms, $map, $n);
                $map[$n] = $hit[0];
                $out .= '<x i="' . $n . '"/>';
                ++$n;
                $pos = $hit[1] + strlen($hit[0]);
            }
        }
        $out .= self::protectTerms(substr($text, $pos), $terms, $map, $n);

        return [$out, $map];
    }

    protected static function protectTerms($chunk, array $terms, array &$map, &$n)
    {
        if ($chunk === '') {
            return '';
        }
        if (!$terms) {
            return htmlspecialchars($chunk, ENT_NOQUOTES, 'UTF-8');
        }
        $re = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(function ($t) { return preg_quote($t, '/'); }, array_keys($terms))) . ')(?![\p{L}\p{N}])/iu';
        $out = '';
        $pos = 0;
        if (preg_match_all($re, $chunk, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $hit) {
                $out .= htmlspecialchars(substr($chunk, $pos, $hit[1] - $pos), ENT_NOQUOTES, 'UTF-8');
                $replacement = $hit[0];
                foreach ($terms as $from => $to) {
                    if (Tools::strtolower($from) === Tools::strtolower($hit[0])) {
                        $replacement = $from === $to ? $hit[0] : $to;
                        break;
                    }
                }
                $map[$n] = $replacement;
                $out .= '<x i="' . $n . '"/>';
                ++$n;
                $pos = $hit[1] + strlen($hit[0]);
            }
        }

        return $out . htmlspecialchars(substr($chunk, $pos), ENT_NOQUOTES, 'UTF-8');
    }

    /** @return string|false texto con los huecos devueltos, o false si falta alguno */
    public static function restore($xml, array $map)
    {
        $seen = [];
        $out = preg_replace_callback('/<x\s+i="(\d+)"\s*\/?>(?:<\/x>)?/', function ($m) use ($map, &$seen) {
            $i = (int) $m[1];
            $seen[$i] = isset($seen[$i]) ? $seen[$i] + 1 : 1;

            return isset($map[$i]) ? "\x01" . $i . "\x02" : '';
        }, (string) $xml);
        foreach ($map as $i => $unused) {
            if (!isset($seen[$i]) || $seen[$i] !== 1) {
                return false;
            }
        }
        $out = html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $out = preg_replace_callback('/\x01(\d+)\x02/', function ($m) use ($map) {
            return $map[(int) $m[1]];
        }, $out);

        return $out;
    }

    /* ------------------------------------------------------------------ */
    /*  Traducir                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * @param array  $texts  [id => texto original]
     * @param string $iso    idioma de destino (iso de PrestaShop)
     * @param string $source idioma del original (iso) o '' para que lo detecte DeepL
     *
     * @return array [[id => traducción], [id => motivo del error], caracteres enviados]
     */
    public function translate(array $texts, $iso, $source = 'en')
    {
        $target = self::targetFor($iso);
        if ($target === '') {
            throw new Exception('DeepL no traduce al idioma «' . $iso . '»: elija su código de DeepL en la configuración del módulo.');
        }
        $formality = (string) Configuration::get('JT_FORMALITY');
        $done = [];
        $errors = [];
        $sent = 0;
        $todo = [];
        $db = Db::getInstance();
        foreach ($texts as $id => $t) {
            $t = (string) $t;
            $lead = preg_match('/^\s+/u', $t, $lm) ? $lm[0] : '';
            $trail = preg_match('/\s+$/u', $t, $tm) ? $tm[0] : '';
            $core = trim($t);
            if ($core === '') {
                $done[$id] = $t;
                continue;
            }
            $hash = sha1($target . '|' . $formality . '|' . $source . '|' . Configuration::get('JT_NOTRANS') . '|' . Configuration::get('JT_FORCED') . '|' . $core);
            $cached = $db->getValue('SELECT `translated` FROM `' . _DB_PREFIX_ . 'jt_cache` WHERE `hash` = \'' . pSQL($hash) . '\'');
            if ($cached !== false && $cached !== null) {
                $done[$id] = $lead . $cached . $trail;
                continue;
            }
            list($xml, $map) = self::protect($core, $iso);
            if (trim(preg_replace('/<x i="\d+"\/>/', '', $xml)) === '') {
                $done[$id] = $t; // solo huecos: no hay nada que traducir
                continue;
            }
            $todo[$id] = ['xml' => $xml, 'map' => $map, 'hash' => $hash, 'lead' => $lead, 'trail' => $trail];
        }
        foreach (array_chunk($todo, self::CHUNK, true) as $chunk) {
            $payload = [
                'text' => array_values(array_map(function ($x) { return $x['xml']; }, $chunk)),
                'target_lang' => $target,
                'tag_handling' => 'xml',
                'ignore_tags' => ['x'],
                'preserve_formatting' => true,
            ];
            if (self::sourceCode($source) !== '') {
                $payload['source_lang'] = self::sourceCode($source);
            }
            if (in_array($target, self::$formal, true) && in_array($formality, ['less', 'more'], true)) {
                $payload['formality'] = 'prefer_' . $formality;
            }
            foreach ($payload['text'] as $x) {
                $sent += Tools::strlen($x);
            }
            $res = $this->call('translate', $payload);
            $tr = isset($res['translations']) ? $res['translations'] : [];
            $i = 0;
            foreach ($chunk as $id => $x) {
                if (!isset($tr[$i]['text'])) {
                    $errors[$id] = 'DeepL no devolvió traducción.';
                    ++$i;
                    continue;
                }
                $back = self::restore($tr[$i]['text'], $x['map']);
                ++$i;
                if ($back === false) {
                    $errors[$id] = 'DeepL ha cambiado o quitado algún hueco (%s, {…}, etiquetas…): no se guarda; tradúzcalo a mano.';
                    continue;
                }
                $done[$id] = $x['lead'] . $back . $x['trail'];
                $db->execute('REPLACE INTO `' . _DB_PREFIX_ . 'jt_cache` (`hash`, `target`, `translated`, `date_add`) VALUES (\'' . pSQL($x['hash']) . '\', \'' . pSQL($target) . '\', \'' . pSQL($back, true) . '\', NOW())');
            }
        }

        return [$done, $errors, $sent];
    }

    /* ------------------------------------------------------------------ */
    /*  Contenido del catálogo (productos, categorías…)                    */
    /* ------------------------------------------------------------------ */

    /** marca las palabras de «No traducir» y «Traducir siempre así» para que DeepL no las toque (modo HTML) */
    protected static function markTerms($html, $iso)
    {
        $terms = [];
        foreach (self::forced($iso) as $from => $to) {
            $terms[$from] = $to;
        }
        foreach (self::noTranslate() as $w) {
            if (!isset($terms[$w])) {
                $terms[$w] = $w;
            }
        }
        if (!$terms) {
            return $html;
        }
        $re = '/(?<![\p{L}\p{N}])(' . implode('|', array_map(function ($t) { return preg_quote(htmlspecialchars($t, ENT_NOQUOTES, 'UTF-8'), '/'); }, array_keys($terms))) . ')(?![\p{L}\p{N}])/iu';
        // solo en el texto, no dentro de las etiquetas
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($part === '' || $part[0] === '<') {
                continue;
            }
            $parts[$i] = preg_replace_callback($re, function ($m) use ($terms) {
                $out = $m[1];
                foreach ($terms as $from => $to) {
                    if (Tools::strtolower(htmlspecialchars($from, ENT_NOQUOTES, 'UTF-8')) === Tools::strtolower($m[1])) {
                        $out = $from === $to ? $m[1] : htmlspecialchars($to, ENT_NOQUOTES, 'UTF-8');
                        // «Horquilla» → «Garfo» si en el texto va con mayúscula
                        $first = mb_substr($m[1], 0, 1, 'UTF-8');
                        if ($from !== $to && $first !== mb_strtolower($first, 'UTF-8')) {
                            $out = mb_strtoupper(mb_substr($out, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($out, 1, null, 'UTF-8');
                        }
                        break;
                    }
                }

                return '<span translate="no" data-jt="1">' . $out . '</span>';
            }, $part);
        }

        return implode('', $parts);
    }

    protected static function unmarkTerms($html)
    {
        return preg_replace('/<span\s+translate="no"\s+data-jt="1"\s*>(.*?)<\/span>/su', '$1', $html);
    }

    /**
     * Traduce textos del catálogo. HTML de las descripciones se respeta (tag_handling=html).
     *
     * @param array  $texts  [id => texto]
     * @param bool   $html   true en descripciones; false en nombres, metas… (se devuelve texto plano)
     * @param int    $budget caracteres máximos a enviar (0 = sin límite); lo que no cabe queda sin hacer
     *
     * @return array [[id => traducción], [id => motivo], caracteres enviados]
     */
    public function translateContent(array $texts, $iso, $source, $html, $budget = 0)
    {
        $target = self::targetFor($iso);
        if ($target === '') {
            throw new Exception('DeepL no traduce al idioma «' . $iso . '»: póngale su código en «Códigos de DeepL por idioma».');
        }
        $formality = (string) Configuration::get('JT_FORMALITY');
        $sig = $target . '|' . $formality . '|' . $source . '|' . Configuration::get('JT_NOTRANS') . '|' . Configuration::get('JT_FORCED') . '|' . ($html ? 'h' : 't') . '|';
        $db = Db::getInstance();
        $done = $errors = $todo = [];
        $sent = 0;
        foreach ($texts as $id => $t) {
            $t = (string) $t;
            if (trim($t) === '') {
                $done[$id] = $t;
                continue;
            }
            $hash = sha1('c|' . $sig . $t);
            $cached = $db->getValue('SELECT `translated` FROM `' . _DB_PREFIX_ . 'jt_cache` WHERE `hash` = \'' . pSQL($hash) . '\'');
            if ($cached !== false && $cached !== null) {
                $done[$id] = (string) $cached;
                continue;
            }
            $in = $html ? $t : htmlspecialchars($t, ENT_NOQUOTES, 'UTF-8');
            $in = self::markTerms($in, $iso);
            if (strlen($in) > 120000) {
                $errors[$id] = 'Texto demasiado largo para DeepL (más de 120 KB): tradúzcalo a mano.';
                continue;
            }
            $todo[$id] = ['in' => $in, 'hash' => $hash, 'len' => Tools::strlen($t)];
        }
        // peticiones de hasta 50 textos y ~100 KB
        $chunks = [];
        $cur = [];
        $size = 0;
        foreach ($todo as $id => $x) {
            if ($cur && (count($cur) >= 50 || $size + strlen($x['in']) > 100000)) {
                $chunks[] = $cur;
                $cur = [];
                $size = 0;
            }
            $cur[$id] = $x;
            $size += strlen($x['in']);
        }
        if ($cur) {
            $chunks[] = $cur;
        }
        foreach ($chunks as $chunk) {
            $len = 0;
            foreach ($chunk as $x) {
                $len += $x['len'];
            }
            if ($budget > 0 && $sent > 0 && $sent + $len > $budget) {
                break; // no cabe en esta pasada: queda para la siguiente
            }
            $payload = [
                'text' => array_values(array_map(function ($x) { return $x['in']; }, $chunk)),
                'target_lang' => $target,
                'tag_handling' => 'html',
                'preserve_formatting' => true,
            ];
            if (self::sourceCode($source) !== '') {
                $payload['source_lang'] = self::sourceCode($source);
            }
            if (in_array($target, self::$formal, true) && in_array($formality, ['less', 'more'], true)) {
                $payload['formality'] = 'prefer_' . $formality;
            }
            $res = $this->call('translate', $payload);
            $sent += $len;
            $tr = isset($res['translations']) ? $res['translations'] : [];
            $i = 0;
            foreach ($chunk as $id => $x) {
                if (!isset($tr[$i]['text'])) {
                    $errors[$id] = 'DeepL no devolvió traducción.';
                    ++$i;
                    continue;
                }
                $out = self::unmarkTerms($tr[$i]['text']);
                ++$i;
                if (!$html) {
                    $out = trim(html_entity_decode(strip_tags($out), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
                $done[$id] = $out;
                $db->execute('REPLACE INTO `' . _DB_PREFIX_ . 'jt_cache` (`hash`, `target`, `translated`, `date_add`) VALUES (\'' . pSQL($x['hash']) . '\', \'' . pSQL($target) . '\', \'' . pSQL($out, true) . '\', NOW())');
            }
        }

        return [$done, $errors, $sent];
    }
}
