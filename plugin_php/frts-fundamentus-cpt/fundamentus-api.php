<?php
/**
 * Plugin Name: Fundamentus API (Cache + Detalhes)
 * Description: Endpoint REST para extrair dados do Fundamentus (lista + detalhes por ticker), com cache e parâmetros.
 * Version: 1.1.0
 * Author: Rodrigo Freitas
 */

if (!defined('ABSPATH')) { exit; }

add_action('rest_api_init', function () {
    register_rest_route('fundamentus/v1', '/dados', [
        'methods'  => 'GET',
        'callback' => 'fundamentus_api_handle',
        'permission_callback' => '__return_true',
        'args' => [
            'tickers' => ['type' => 'string', 'required' => false],
            'limit'   => ['type' => 'integer', 'required' => false, 'default' => 20],
            'refresh' => ['type' => 'boolean', 'required' => false, 'default' => false],
        ]
    ]);
});

/**
 * Handler principal do endpoint.
 */
function fundamentus_api_handle(WP_REST_Request $req) {
    $tickersParam = trim((string) $req->get_param('tickers'));
    $limit        = (int) $req->get_param('limit');
    $refresh      = (bool) $req->get_param('refresh');

    $tickersFilter = [];
    if ($tickersParam !== '') {
        $tickersFilter = array_filter(array_map('trim', explode(',', $tickersParam)));
        $limit = count($tickersFilter); // quando tickers são passados, ignora limit
    }

    $cache_key = 'fundamentus_api_v1_' . md5($tickersParam . '|' . $limit);
    if (!$refresh) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return rest_ensure_response($cached);
        }
    }

    // 1) Busca lista (resultado.php)
    $lista = fundamentus_fetch_lista($limit, $tickersFilter);
    if (is_wp_error($lista)) {
        return $lista;
    }

    // 2) Para cada ticker, busca detalhes (detalhes.php?papel=)
    $saida = [];
    foreach ($lista as $row) {
        $ticker = $row['ticker'];
        $detalhes = fundamentus_fetch_detalhes_ticker($ticker);

        // Monte resposta final unindo lista + detalhes
        $saida[] = array_merge(
            [
                'ticker'           => $ticker,
                'ativo'            => $row['ativo'] ?? null,
                'preco'            => $row['preco'] ?? null,
                'variacao_diaria'  => $row['variacao_diaria'] ?? null, // do resultado.php (“Dia”)
            ],
            $detalhes
        );

        // Dorme pequeno intervalo para não “martelar” o site
        usleep(150000); // 0.15s
    }

    // Cache 12h (ajuste se quiser)
    set_transient($cache_key, $saida, 12 * HOUR_IN_SECONDS);

    return rest_ensure_response($saida);
}

/**
 * Busca a lista de papéis em resultado.php e mapeia colunas dinamicamente
 * Retorna array de: [ ticker, ativo (nome), preco, variacao_diaria ]
 * Se $tickersFilter não estiver vazio, filtra apenas esses papéis.
 */
function fundamentus_fetch_lista($limit = 20, array $tickersFilter = []) {
    $url = 'https://www.fundamentus.com.br/resultado.php';
    $html = fundamentus_http_get($url);
    if (!$html) {
        return new WP_Error('fundamentus_lista_erro', 'Falha ao obter resultado.php', ['status' => 502]);
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    libxml_clear_errors();
    $xp  = new DOMXPath($dom);

    // Tabela principal costuma ter id="resultado"
    $rows = $xp->query('//table[@id="resultado"]//tr');
    if (!$rows || $rows->length === 0) {
        return new WP_Error('fundamentus_lista_vazia', 'Tabela de resultado não encontrada', ['status' => 502]);
    }

    // Mapa de colunas por cabeçalho (para ser resiliente a ordem/nomes)
    $headerMap = [];
    $out = [];
    foreach ($rows as $i => $tr) {
        $ths = $tr->getElementsByTagName('th');
        $tds = $tr->getElementsByTagName('td');

        if ($ths->length) {
            // Cabeçalho — construir mapa
            foreach ($ths as $idx => $th) {
                $label = fundamentus_norm_label($th->textContent);
                $headerMap[$label] = $idx;
            }
            continue;
        }

        if ($tds->length === 0) continue;

        // Campos mínimos esperados
        $ticker      = fundamentus_cell($tds, fundamentus_header_index($headerMap, ['papel', 'ticker']));
        $ativo       = fundamentus_cell($tds, fundamentus_header_index($headerMap, ['empresa', 'ativo', 'nome']));
        $preco       = fundamentus_to_number(fundamentus_cell($tds, fundamentus_header_index($headerMap, ['cotacao', 'preco', 'último']))); // BRL
        $variacaoDia = fundamentus_cell($tds, fundamentus_header_index($headerMap, ['dia', 'var_dia', 'variaçao_dia', 'variação']));

        if ($ticker === null || $ticker === '') continue;

        if (!empty($tickersFilter) && !in_array($ticker, $tickersFilter, true)) {
            continue;
        }

        $out[] = [
            'ticker' => $ticker,
            'ativo'  => $ativo,
            'preco'  => $preco,
            'variacao_diaria' => fundamentus_percent_to_float($variacaoDia),
        ];

        if (empty($tickersFilter) && count($out) >= $limit) break;
    }

    return $out;
}

/**
 * Busca página de detalhes do papel e extrai indicadores.
 * Retorna array com as chaves pedidas; ausentes => null.
 */
function fundamentus_fetch_detalhes_ticker($ticker) {
    $url = 'https://www.fundamentus.com.br/detalhes.php?papel=' . urlencode($ticker);
    $html = fundamentus_http_get($url);
    if (!$html) {
        return fundamentus_empty_details();
    }

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    libxml_clear_errors();
    $xp  = new DOMXPath($dom);

    $get = function(array $labelsPossible) use ($xp) {
        return fundamentus_find_value_by_labels($xp, $labelsPossible);
    };

    // Campos principais (tentamos múltiplas variantes de label para robustez)
    $receita_total        = fundamentus_to_number($get(['Receita líquida', 'Receita líquida (12m)', 'Receita', 'Receita Líquida']));
    $desp_operacionais    = fundamentus_to_number($get(['Desp. operacionais', 'Despesas operacionais', 'Despesas Operacionais']));
    $margem_bruta         = fundamentus_percent_to_float($get(['Margem bruta', 'Mrg. Bruta', 'Margem Bruta']));
    $margem_liquida       = fundamentus_percent_to_float($get(['Margem líquida', 'Mrg. Líquida', 'Margem Líquida']));
    $roa                  = fundamentus_percent_to_float($get(['ROA', 'Retorno s/ Ativos']));
    $lair                 = fundamentus_to_number($get(['LAIR', 'Lucro antes do IR e CSLL', 'Lucro antes do imposto'])); // LAIR
    $lucro_liquido        = fundamentus_to_number($get(['Lucro líquido', 'Lucro Líquido']));
    $lpa                  = fundamentus_to_number($get(['LPA', 'Lucro/ação']));
    $contas_receber_pct   = fundamentus_percent_to_float($get(['Contas a receber (%)', 'Ctas a receber (%)', 'Ctas a receber/Ativo (%)']));
    $ativo_total          = fundamentus_to_number($get(['Ativo', 'Ativo total', 'Ativo Total']));
    $passivo_total        = fundamentus_to_number($get(['Passivo', 'Passivo total', 'Passivo Total']));
    $roe                  = fundamentus_percent_to_float($get(['ROE', 'Retorno s/ Patrimônio']));
    $p_vp                 = fundamentus_to_number($get(['P/VP', 'P/VPA', 'Preço/VP']));
    $liq_corrente         = fundamentus_to_number($get(['Liquidez corrente', 'Liq. Corrente']));

    // Observação: LPA (5 anos) não está disponível como série na página.
    // Você pode mantê-lo como null ou depois criar outro processo que colete histórico.
    $lpa_5_anos = null;

    // IFR não existe no Fundamentus. Mantém null.
    $ifr = null;

    return [
        'receita_total'                => $receita_total,
        'despesas_operacionais'        => $desp_operacionais,
        'margem_lucro_bruta'           => $margem_bruta,
        'margem_lucro_liquida'         => $margem_liquida,
        'retorno_sobre_ativo_roa'      => $roa,
        'lucro_antes_imposto'          => $lair,
        'lucro_liquido'                => $lucro_liquido,
        'lpa'                          => $lpa,
        'lpa_5_anos'                   => $lpa_5_anos,
        'contas_a_receber_pct'         => $contas_receber_pct,
        'ativo_total'                  => $ativo_total,
        'passivo_total'                => $passivo_total,
        'retorno_sobre_patrimonio_roe' => $roe,
        'p_vp'                         => $p_vp,
        'liquidez_corrente'            => $liq_corrente,
        'ifr'                          => $ifr,
    ];
}

/**
 * Helpers — HTTP com headers decentes
 */
function fundamentus_http_get($url) {
    // Tente wp_remote_get primeiro, cai para cURL se precisar.
    $args = [
        'headers' => [
            'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Accept-Language' => 'pt-BR,pt;q=0.9,en;q=0.8',
        ],
        'timeout' => 20,
    ];
    $response = wp_remote_get($url, $args);

    if (!is_wp_error($response)) {
        $code = wp_remote_retrieve_response_code($response);
        if ($code >= 200 && $code < 300) {
            $body = wp_remote_retrieve_body($response);
            if (!empty($body)) return $body;
        }
    }

    // fallback cURL
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            CURLOPT_HTTPHEADER => ['Accept-Language: pt-BR,pt;q=0.9,en;q=0.8'],
        ]);
        $data = curl_exec($ch);
        curl_close($ch);
        if ($data) return $data;
    }

    return null;
}

/**
 * Encontra valor por rótulo (resiliente a estrutura):
 * Procura por células contendo o texto do rótulo e pega a célula vizinha (mesma linha).
 */
function fundamentus_find_value_by_labels(DOMXPath $xp, array $labels) {
    foreach ($labels as $raw) {
        $label = trim($raw);
        if ($label === '') continue;

        // Estratégias:
        // 1) <td>LABEL</td><td>VALOR</td>
        $q1 = sprintf('//table//tr/td[normalize-space()="%s"]/following-sibling::td[1]', $label);
        $n1 = $xp->query($q1);
        if ($n1 && $n1->length) return trim($n1->item(0)->textContent);

        // 2) Contém texto (caso venha com espaços/pontuação extra)
        $q2 = sprintf('//table//tr/td[contains(normalize-space(), "%s")]/following-sibling::td[1]', $label);
        $n2 = $xp->query($q2);
        if ($n2 && $n2->length) return trim($n2->item(0)->textContent);

        // 3) <th>LABEL</th><td>VALOR</td>
        $q3 = sprintf('//table//tr/th[normalize-space()="%s"]/following-sibling::td[1]', $label);
        $n3 = $xp->query($q3);
        if ($n3 && $n3->length) return trim($n3->item(0)->textContent);

        // 4) <td><b>LABEL</b></td><td>VALOR</td>
        $q4 = sprintf('//table//tr/td[.//b[normalize-space()="%s"]]/following-sibling::td[1]', $label);
        $n4 = $xp->query($q4);
        if ($n4 && $n4->length) return trim($n4->item(0)->textContent);
    }
    return null;
}

/** Normaliza label para header map */
function fundamentus_norm_label($s) {
    $s = mb_strtolower(trim($s), 'UTF-8');
    $s = str_replace(['.', ':', ';', '%', 'ç', 'ã', 'â', 'á', 'é', 'ê', 'í', 'ó', 'ô', 'ú', 'ü', 'ï', 'à', '–', '-', '  '],
                     ['',  '',  '',  '',  'c','a','a','a','e','e','i','o','o','u','u','i','a',' ', ' ', ' '], $s);
    $s = preg_replace('/\s+/', '_', $s);
    return $s;
}

/** Pega índice de coluna por possíveis labels (tolerante) */
function fundamentus_header_index(array $headerMap, array $candidates) {
    foreach ($candidates as $cand) {
        $key = fundamentus_norm_label($cand);
        if (array_key_exists($key, $headerMap)) return $headerMap[$key];
        // match parcial
        foreach ($headerMap as $label => $idx) {
            if (strpos($label, $key) !== false) return $idx;
        }
    }
    return null;
}

/** Lê o texto da coluna pelo índice com segurança */
function fundamentus_cell($tds, $idx) {
    if ($idx === null) return null;
    if ($idx < 0 || $idx >= $tds->length) return null;
    return trim($tds->item($idx)->textContent);
}

/** Converte número no formato pt-BR para float */
function fundamentus_to_number($s) {
    if ($s === null) return null;
    $s = trim($s);
    if ($s === '' || strtoupper($s) === 'N/A') return null;

    // Remove R$, espaços, etc.
    $s = str_replace(['R$', ' '], '', $s);

    // Se for percentual com %, remova e trata separado
    if (strpos($s, '%') !== false) {
        $s = str_replace('%', '', $s);
    }

    // Milhares . e decimal ,
    // Ex.: 1.234.567,89 -> 1234567.89
    $s = str_replace('.', '', $s);
    $s = str_replace(',', '.', $s);

    // Pode ter traço ou vazio
    if ($s === '-' || $s === '') return null;

    // Pode haver valores com notação tipo 1,2 B / M (se aparecer)
    // Tenta extrair número puro
    if (preg_match('/-?\d+(\.\d+)?/', $s, $m)) {
        return (float)$m[0];
    }

    return null;
}

/** Converte percentual "12,34%" => 0.1234 (float) */
function fundamentus_percent_to_float($s) {
    if ($s === null) return null;
    $s = trim($s);
    if ($s === '' || strtoupper($s) === 'N/A') return null;
    $s = str_replace('%', '', $s);
    $s = str_replace('.', '', $s);
    $s = str_replace(',', '.', $s);
    if ($s === '-' || $s === '') return null;
    if (!is_numeric($s)) return null;
    return ((float)$s) / 100.0;
}

/** Estrutura vazia para detalhes (fallback) */
function fundamentus_empty_details() {
    return [
        'receita_total'                => null,
        'despesas_operacionais'        => null,
        'margem_lucro_bruta'           => null,
        'margem_lucro_liquida'         => null,
        'retorno_sobre_ativo_roa'      => null,
        'lucro_antes_imposto'          => null,
        'lucro_liquido'                => null,
        'lpa'                          => null,
        'lpa_5_anos'                   => null,
        'contas_a_receber_pct'         => null,
        'ativo_total'                  => null,
        'passivo_total'                => null,
        'retorno_sobre_patrimonio_roe' => null,
        'p_vp'                         => null,
        'liquidez_corrente'            => null,
        'ifr'                          => null,
    ];
}
