<?php
/**
 * Plugin Name: FRTS - Fundamentus CPT + Endpoint
 * Description: CPT "Ações" com campo Ticker; endpoint /wp-json/fundamentus/v1/dados retorna apenas os tickers cadastrados (ou os enviados via ?tickers=).
 * Version: 1.0.0
 * Author: Rodrigo Freitas
 */

if (!defined('ABSPATH')) { exit; }

class FRTS_Fundamentus_Select {
    const CPT = 'acao';
    const META_TICKER = '_frts_ticker';
    const TRANSIENT_KEY = 'frts_fundamentus_cache_all';
    const TRANSIENT_TTL = 12 * HOUR_IN_SECONDS; // cache 12h

    public function __construct() {
        add_action('init', [$this, 'register_cpt']);
        // Metabox (fallback caso não use ACF)
        add_action('add_meta_boxes', [$this, 'add_ticker_metabox']);
        add_action('save_post', [$this, 'save_ticker_metabox']);

        // REST route
        add_action('rest_api_init', [$this, 'register_rest_routes']);
    }

    public function register_cpt() {
        $labels = [
            'name' => 'Ações',
            'singular_name' => 'Ação',
            'add_new_item' => 'Adicionar Ação',
            'edit_item' => 'Editar Ação',
            'new_item' => 'Nova Ação',
            'view_item' => 'Ver Ação',
            'search_items' => 'Buscar Ações',
            'not_found' => 'Nenhuma ação encontrada',
            'menu_name' => 'Ações',
        ];
        $args = [
            'labels' => $labels,
            'public' => true,
            'show_in_rest' => true,
            'supports' => ['title'], // usamos o meta/ACF para armazenar o ticker
            'menu_icon' => 'dashicons-chart-line',
        ];
        register_post_type(self::CPT, $args);
    }

    /** ========== ACF ==========
     * Se você usa ACF, crie um campo de texto chamado "ticker" no CPT "Ações".
     * O plugin abaixo detecta ACF (get_field) automaticamente.
     * Caso NÃO use ACF, a metabox abaixo funciona como fallback.
     */

    public function add_ticker_metabox() {
        // Só adiciona metabox se ACF não estiver ativo
        if (!function_exists('get_field')) {
            add_meta_box(
                'frts_ticker_box',
                'Ticker da Ação',
                [$this, 'render_ticker_metabox'],
                self::CPT,
                'side',
                'default'
            );
        }
    }

    public function render_ticker_metabox($post) {
        $value = get_post_meta($post->ID, self::META_TICKER, true);
        wp_nonce_field('frts_ticker_nonce', 'frts_ticker_nonce_field');
        echo '<p><label for="frts_ticker_input">Ticker (ex: VALE3, PETR4)</label></p>';
        echo '<input type="text" id="frts_ticker_input" name="frts_ticker_input" value="' . esc_attr($value) . '" class="widefat" />';
    }

    public function save_ticker_metabox($post_id) {
        if (!isset($_POST['frts_ticker_nonce_field']) || !wp_verify_nonce($_POST['frts_ticker_nonce_field'], 'frts_ticker_nonce')) return;
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!current_user_can('edit_post', $post_id)) return;

        if (isset($_POST['frts_ticker_input'])) {
            $ticker = strtoupper(sanitize_text_field($_POST['frts_ticker_input']));
            update_post_meta($post_id, self::META_TICKER, $ticker);
        }
    }

    /** Helper: retorna lista de tickers do CPT (publicados) */
    public static function get_selected_tickers(): array {
        $args = [
            'post_type' => self::CPT,
            'post_status' => 'publish',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'no_found_rows' => true,
        ];
        $ids = get_posts($args);
        $tickers = [];

        foreach ($ids as $id) {
            // Prioriza ACF, se existir campo 'ticker'
            if (function_exists('get_field')) {
                $t = get_field('ticker', $id);
                if ($t) $tickers[] = strtoupper(trim($t));
            } else {
                $t = get_post_meta($id, self::META_TICKER, true);
                if ($t) $tickers[] = strtoupper(trim($t));
            }
        }

        // remove vazios e duplicados
        $tickers = array_filter(array_unique($tickers));
        return array_values($tickers);
    }

    /** ========= SUA FUNÇÃO DE SCRAPER =========
     * Troque a função abaixo para chamar a SUA função existente que busca os dados do Fundamentus.
     * Ela deve retornar um array de arrays com pelo menos a chave 'ticker' (ex.: [ ['ticker'=>'VALE3', ...], ... ]).
     * Se você já tem isso noutro plugin/arquivo, apenas chame-a aqui.
     */
    private static function frts_fetch_all_from_fundamentus(): array {
        return function_exists('frts_fundamentus_get_all') ? frts_fundamentus_get_all() : [];

        // Placeholder seguro:
        $cached = get_transient(self::TRANSIENT_KEY);
        if ($cached && is_array($cached)) {
            return $cached;
        }

        // *** SUBSTITUA ESTE BLOCO pelo seu scraper original ***
        // Aqui deixamos vazio para não sobrecarregar. Retorne [] se não tiver nada.
        $all = []; // ← retorne todos os ativos aqui (lista completa)
        // *** FIM SUBSTITUIR ***

        if (!empty($all)) {
            set_transient(self::TRANSIENT_KEY, $all, self::TRANSIENT_TTL);
        }
        return $all;
    }

    /** Filtra um array (retornado pelo scraper) mantendo só os tickers desejados */
    private static function filter_by_tickers(array $all, array $tickers): array {
        if (empty($tickers)) return [];
        $set = array_flip(array_map('strtoupper', $tickers));
        $out = [];
        foreach ($all as $row) {
            if (!is_array($row)) continue;
            if (!isset($row['ticker'])) continue;
            $tk = strtoupper(trim($row['ticker']));
            if (isset($set[$tk])) $out[] = $row;
        }
        return $out;
    }

    public function register_rest_routes() {
        register_rest_route('fundamentus/v1', '/dados', [
            'methods'  => WP_REST_Server::READABLE,
            'callback' => [$this, 'rest_dados'],
            'permission_callback' => '__return_true',
            'args' => [
                'tickers' => [
                    'description' => 'Lista de tickers separados por vírgula para filtrar',
                    'type' => 'string',
                    'required' => false,
                ],
                'refresh' => [
                    'description' => 'Se 1, ignora cache interno',
                    'type' => 'boolean',
                    'required' => false,
                ],
            ],
        ]);
    }

    public function rest_dados(WP_REST_Request $req) {
        $tickers_param = trim((string)$req->get_param('tickers'));
        $refresh = (int)$req->get_param('refresh') === 1;

        // 1) Determina a lista de tickers-alvo
        if (!empty($tickers_param)) {
            $tickers = array_filter(array_map(function($t){ return strtoupper(trim($t)); }, explode(',', $tickers_param)));
        } else {
            $tickers = self::get_selected_tickers(); // ← do CPT
        }

        if (empty($tickers)) {
            return new WP_REST_Response([], 200);
        }

        // 2) Se refresh=1, limpa cache
        if ($refresh) {
            delete_transient(self::TRANSIENT_KEY);
        }

        // 3) Busca todos os dados e filtra pelos tickers desejados
        $all = self::frts_fetch_all_from_fundamentus();
        $filtered = self::filter_by_tickers($all, $tickers);

        return new WP_REST_Response(array_values($filtered), 200);
    }
}

new FRTS_Fundamentus_Select();
