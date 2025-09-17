<?php
/**
 * Plugin Name: Bundle Save Lite
 * Description: UI leve de "Bundle & Save" (somente frontend). Mostra tiers de quantidade antes do botão de compra; atualiza a quantidade e (opcionalmente) o texto do botão. Sem mexer em preço/carrinho.
 * Author: ChatGPT
 * Version: 1.0.0
 * License: GPLv2 or later
 * Text Domain: bundle-save-lite
 */

if (!defined('ABSPATH')) { exit; }

class BSL_Plugin {
    private $rendered_once = false;
    const OPT_SETTINGS  = 'bsl_settings';
    const OPT_CAMPAIGNS = 'bsl_campaigns';

    public function __construct() {
        // Admin
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'handle_admin_post']);

        // Front
        add_action('wp', [$this, 'maybe_hook_frontend']); // decide se tem campanha aplicável
        add_shortcode('bundle_save', [$this, 'shortcode_render']);
    }

    /* =====================
     * Admin
     * ===================== */
    public function admin_menu() {
        add_menu_page(
            __('Bundle & Save', 'bundle-save-lite'),
            __('Bundle & Save', 'bundle-save-lite'),
            'manage_options',
            'bsl_root',
            [$this, 'page_campaigns'],
            'dashicons-screenoptions',
            58
        );

        add_submenu_page(
            'bsl_root',
            __('Criar campanha', 'bundle-save-lite'),
            __('Criar campanha', 'bundle-save-lite'),
            'manage_options',
            'bsl_root', // mesma slug vira a página default
            [$this, 'page_campaigns']
        );
        add_submenu_page(
            'bsl_root',
            __('Todas as ofertas', 'bundle-save-lite'),
            __('Todas as ofertas', 'bundle-save-lite'),
            'manage_options',
            'bsl_all',
            [$this, 'page_all']
        );

        add_submenu_page(
            'bsl_root',
            __('Configurações', 'bundle-save-lite'),
            __('Configurações', 'bundle-save-lite'),
            'manage_options',
            'bsl_settings',
            [$this, 'page_settings']
        );
    }

    private function get_settings() {
        $defaults = [
            'primary' => '#0ea5e9',
            'bg' => '#ffffff',
            'bg_active' => '#e6f6fe',
            'border' => '#e5e7eb',
            'radius' => 16,
            'shadow' => 1,
            'columns_desktop' => 3,
            'update_qty' => 1,
            'update_cta' => 1,
            'cta_template' => 'Comprar contraentrega – {qty} unid.',
            'position_hook' => 'woocommerce_before_add_to_cart_button', // antes do botão
            'position_priority' => 9,
        ];
        $opts = get_option(self::OPT_SETTINGS, []);
        return wp_parse_args($opts, $defaults);
    }

    private function get_campaigns() {
        $c = get_option(self::OPT_CAMPAIGNS, []);
        if (!is_array($c)) $c = [];
        return $c;
    }

    private function save_campaign($data) {
        $campaigns = $this->get_campaigns();
        if (empty($data['id'])) {
            $data['id'] = wp_generate_uuid4();
            $campaigns[] = $data;
        } else {
            foreach ($campaigns as &$c) {
                if ($c['id'] === $data['id']) { $c = $data; break; }
            }
        }
        update_option(self::OPT_CAMPAIGNS, array_values($campaigns), false);
        return $data['id'];
    }

    private function delete_campaign($id) {
        $campaigns = $this->get_campaigns();
        $campaigns = array_values(array_filter($campaigns, function($c) use ($id){ return $c['id'] !== $id; }));
        update_option(self::OPT_CAMPAIGNS, $campaigns, false);
    }

    public function handle_admin_post() {
        if (!is_admin()) return;

        // Save settings
        if (isset($_POST['bsl_action']) && $_POST['bsl_action']==='save_settings') {
            check_admin_referer('bsl_save_settings');
            $s = $this->get_settings();
            $s['primary']  = sanitize_hex_color($_POST['primary'] ?? $s['primary']);
            $s['bg']       = sanitize_hex_color($_POST['bg'] ?? $s['bg']);
            $s['bg_active']= sanitize_hex_color($_POST['bg_active'] ?? $s['bg_active']);
            $s['border']   = sanitize_hex_color($_POST['border'] ?? $s['border']);
            $s['radius']   = max(0, intval($_POST['radius'] ?? $s['radius']));
            $s['shadow']   = isset($_POST['shadow']) ? 1 : 0;
            $s['columns_desktop'] = max(1, intval($_POST['columns_desktop'] ?? 3));
            $s['update_qty']= isset($_POST['update_qty']) ? 1 : 0;
            $s['update_cta']= isset($_POST['update_cta']) ? 1 : 0;
            $s['cta_template'] = sanitize_text_field($_POST['cta_template'] ?? $s['cta_template']);
            $s['position_hook']= sanitize_text_field($_POST['position_hook'] ?? $s['position_hook']);
            $s['position_priority']= intval($_POST['position_priority'] ?? 9);
            update_option(self::OPT_SETTINGS, $s, false);
            wp_redirect(add_query_arg(['page'=>'bsl_settings','updated'=>'1'], admin_url('admin.php')));
            exit;
        }

        // Save campaign
        if (isset($_POST['bsl_action']) && $_POST['bsl_action']==='save_campaign') {
            check_admin_referer('bsl_save_campaign');

            $data = [
                'id' => sanitize_text_field($_POST['id'] ?? ''),
                'active' => isset($_POST['active']) ? 1 : 0,
                'name' => sanitize_text_field($_POST['name'] ?? ''),
                'scope' => in_array($_POST['scope'] ?? 'all', ['all','products','categories']) ? $_POST['scope'] : 'all',
                'product_ids' => array_filter(array_map('intval', explode(',', sanitize_text_field($_POST['product_ids'] ?? '')))),
                'category_ids'=> array_filter(array_map('intval', explode(',', sanitize_text_field($_POST['category_ids'] ?? '')))),
                'title' => sanitize_text_field($_POST['title'] ?? ''),
                'subtitle' => sanitize_text_field($_POST['subtitle'] ?? ''),
                'default_tier' => max(0, min(2, intval($_POST['default_tier'] ?? 1))), // 0..2
                'tiers' => [],
            ];

            for ($i=0; $i<5; $i++) {
                if (!isset($_POST["tier_qty_$i"])) continue;
                $qty = intval($_POST["tier_qty_$i"]);
                if ($qty<=0) continue;
                $dt = sanitize_text_field($_POST["tier_discount_type_$i"] ?? 'none');
                if (!in_array($dt, ['none','percent','fixed'])) $dt='none';
                $dv = intval($_POST["tier_discount_value_$i"] ?? 0);
                $data['tiers'][] = [
                    'qty' => $qty,
                    'label' => sanitize_text_field($_POST["tier_label_$i"] ?? ''),
                    'sublabel' => sanitize_text_field($_POST["tier_sublabel_$i"] ?? ''),
                    'badge' => sanitize_text_field($_POST["tier_badge_$i"] ?? ''),
                    'discount_type' => $dt,
                    'discount_value' => $dv,
                ];
            }
            if (empty($data['tiers'])) {
                // defaults (ES-CO)
                $data['tiers'] = [
                    ['qty'=>1,'label'=>'1 unidad','sublabel'=>'Para probar','badge'=>'','discount_type'=>'none','discount_value'=>0],
                    ['qty'=>2,'label'=>'2 unidades','sublabel'=>'Ideal para regalar','badge'=>'Más vendido','discount_type'=>'none','discount_value'=>0],
                    ['qty'=>3,'label'=>'3 unidades','sublabel'=>'Mejor costo por unidad','badge'=>'Mejor precio','discount_type'=>'none','discount_value'=>0],
                ];
            }

            $id = $this->save_campaign($data);
            wp_redirect(add_query_arg(['page'=>'bsl_root','saved'=>'1','id'=>$id], admin_url('admin.php')));
            exit;
        }

        // Delete campaign
        if (isset($_GET['bsl_action']) && $_GET['bsl_action']==='delete_campaign' && current_user_can('manage_options')) {
            check_admin_referer('bsl_delete_campaign');
            $id = sanitize_text_field($_GET['id'] ?? '');
            if ($id) $this->delete_campaign($id);
            wp_redirect(add_query_arg(['page'=>'bsl_root','deleted'=>'1'], admin_url('admin.php')));
            exit;
        }
    }

    public function page_campaigns() {
        if (!current_user_can('manage_options')) return;
        $settings = $this->get_settings();
        $campaigns = $this->get_campaigns();
        $edit = null;
        if (isset($_GET['id'])) {
            foreach ($campaigns as $c) { if ($c['id'] === $_GET['id']) { $edit = $c; break; } }
        }
        ?>
        <div class="wrap">
            <h1>Bundle & Save — Criar campanha</h1>
            <?php if (isset($_GET['saved'])): ?><div class="updated notice"><p>Campanha salva.</p></div><?php endif; ?>
            <?php if (isset($_GET['deleted'])): ?><div class="updated notice"><p>Campanha excluída.</p></div><?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('bsl_save_campaign'); ?>
                <input type="hidden" name="bsl_action" value="save_campaign">
                <input type="hidden" name="id" value="<?php echo esc_attr($edit['id'] ?? ''); ?>">

                <table class="form-table" role="presentation">
                    <tr><th scope="row">Ativa</th><td><label><input type="checkbox" name="active" <?php checked(($edit['active'] ?? 1),1); ?>> Ativar campanha</label></td></tr>
                    <tr><th scope="row">Nome interno</th><td><input name="name" type="text" class="regular-text" value="<?php echo esc_attr($edit['name'] ?? 'Campaña principal'); ?>"></td></tr>
                    <tr><th scope="row">Escopo</th>
                        <td>
                            <label><input type="radio" name="scope" value="all" <?php checked(($edit['scope'] ?? 'all'),'all'); ?>> Todos os produtos</label><br>
                            <label><input type="radio" name="scope" value="products" <?php checked(($edit['scope'] ?? '')==='products'); ?>> Produtos específicos (IDs, separados por vírgula)</label><br>
                            <input name="product_ids" type="text" class="regular-text" placeholder="123,456,789" value="<?php echo esc_attr(isset($edit['product_ids'])?implode(',',$edit['product_ids']):''); ?>"><br>
                            <label><input type="radio" name="scope" value="categories" <?php checked(($edit['scope'] ?? '')==='categories'); ?>> Categorias específicas (term IDs, vírgula)</label><br>
                            <input name="category_ids" type="text" class="regular-text" placeholder="12,34" value="<?php echo esc_attr(isset($edit['category_ids'])?implode(',',$edit['category_ids']):''); ?>">
                        </td>
                    </tr>
                    <tr><th scope="row">Título</th><td><input name="title" type="text" class="regular-text" value="<?php echo esc_attr($edit['title'] ?? 'Ahorra más comprando en combo'); ?>"></td></tr>
                    <tr><th scope="row">Subtítulo</th><td><input name="subtitle" type="text" class="regular-text" value="<?php echo esc_attr($edit['subtitle'] ?? 'Elige la cantidad que más te convenga'); ?>"></td></tr>
                    <tr><th scope="row">Tier padrão</th><td>
                        <select name="default_tier">
                            <?php for($i=0;$i<3;$i++): ?>
                                <option value="<?php echo $i; ?>" <?php selected(($edit['default_tier'] ?? 1), $i); ?>><?php echo ($i+1); ?></option>
                            <?php endfor; ?>
                        </select>
                    </td></tr>
                </table>

                <h2 class="title">Tiers</h2>
                <p>Defina até 5 tiers (recomendado 3).</p>
                <table class="widefat striped">
                    <thead><tr><th>#</th><th>Qtd</th><th>Label</th><th>Sub-label</th><th>Badge</th><th>Desc. tipo</th><th>Desc. valor</th></tr></thead>
                    <tbody>
                    <?php
                    $tiers = $edit['tiers'] ?? [
                        ['qty'=>1,'label'=>'1 unidad','sublabel'=>'Para probar','badge'=>''],
                        ['qty'=>2,'label'=>'2 unidades','sublabel'=>'Ideal para regalar','badge'=>'Más vendido'],
                        ['qty'=>3,'label'=>'3 unidades','sublabel'=>'Mejor costo por unidad','badge'=>'Mejor precio'],
                    ];
                    for ($i=0;$i<5;$i++):
                        $t = $tiers[$i] ?? ['qty'=>'','label'=>'','sublabel'=>'','badge'=>'','discount_type'=>'none','discount_value'=>''];
                    ?>
                        <tr>
                            <td><?php echo $i+1; ?></td>
                            <td><input name="tier_qty_<?php echo $i; ?>" type="number" min="1" style="width:80px" value="<?php echo esc_attr($t['qty']); ?>"></td>
                            <td><input name="tier_label_<?php echo $i; ?>" type="text" value="<?php echo esc_attr($t['label']); ?>"></td>
                            <td><input name="tier_sublabel_<?php echo $i; ?>" type="text" value="<?php echo esc_attr($t['sublabel']); ?>"></td>
                            <td><input name="tier_badge_<?php echo $i; ?>" type="text" value="<?php echo esc_attr($t['badge']); ?>"></td>
                        <td>
                                <select name="tier_discount_type_<?php echo $i; ?>">
                                    <?php $dt = $t['discount_type'] ?? 'none'; ?>
                                    <option value="none" <?php selected($dt,'none'); ?>>Nenhum</option>
                                    <option value="percent" <?php selected($dt,'percent'); ?>>%</option>
                                    <option value="fixed" <?php selected($dt,'fixed'); ?>>Fixo (COP)</option>
                                </select>
                            </td>
                            <td><input name="tier_discount_value_<?php echo $i; ?>" type="number" min="0" step="1" value="<?php echo esc_attr($t['discount_value'] ?? ''); ?>" style="width:110px"></td>
                        </tr>
                    <?php endfor; ?>
                    </tbody>
                </table>

                <p class="submit"><button type="submit" class="button button-primary">Salvar campanha</button></p>
            </form>

            <hr>
            <h2>Campanhas existentes</h2>
            <table class="widefat striped">
                <thead><tr><th>Nome</th><th>Ativa</th><th>Escopo</th><th>Aplicação</th><th>Ações</th></tr></thead>
                <tbody>
                <?php if (empty($campaigns)): ?>
                    <tr><td colspan="5">Nenhuma campanha criada.</td></tr>
                <?php else: foreach ($campaigns as $c): ?>
                    <tr>
                        <td><?php echo esc_html($c['name']); ?></td>
                        <td><?php echo !empty($c['active']) ? 'Sim' : 'Não'; ?></td>
                        <td><?php echo esc_html($c['scope']); ?></td>
                        <td>
                            <?php
                            if (($c['scope'] ?? 'all')==='products') {
                                echo 'Produtos: ' . esc_html(implode(',', $c['product_ids'] ?? []));
                            } elseif (($c['scope'] ?? 'all')==='categories') {
                                echo 'Categorias: ' . esc_html(implode(',', $c['category_ids'] ?? []));
                            } else {
                                echo 'Todos os produtos';
                            }
                            ?>
                        </td>
                        <td>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page'=>'bsl_root','id'=>$c['id']], admin_url('admin.php'))); ?>">Editar</a>
                            <a class="button button-link-delete" href="<?php echo wp_nonce_url(add_query_arg(['page'=>'bsl_root','bsl_action'=>'delete_campaign','id'=>$c['id']], admin_url('admin.php')), 'bsl_delete_campaign'); ?>" onclick="return confirm('Excluir esta campanha?')">Excluir</a>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function page_all() {
        if (!current_user_can('manage_options')) return;
        $campaigns = $this->get_campaigns();
        ?>
        <div class="wrap">
            <h1>Todas as ofertas</h1>
            <table class="widefat striped">
                <thead><tr><th>Nome</th><th>Ativa</th><th>Escopo</th><th>Aplicação</th><th>Tiers</th><th>Ações</th></tr></thead>
                <tbody>
                <?php if (empty($campaigns)): ?>
                    <tr><td colspan="6">Nenhuma campanha criada.</td></tr>
                <?php else: foreach ($campaigns as $c): ?>
                    <tr>
                        <td><?php echo esc_html($c['name']); ?></td>
                        <td><?php echo !empty($c['active']) ? 'Sim' : 'Não'; ?></td>
                        <td><?php echo esc_html($c['scope']); ?></td>
                        <td>
                            <?php
                            if (($c['scope'] ?? 'all')==='products') {
                                echo 'Produtos: ' . esc_html(implode(',', $c['product_ids'] ?? []));
                            } elseif (($c['scope'] ?? 'all')==='categories') {
                                echo 'Categorias: ' . esc_html(implode(',', $c['category_ids'] ?? []));
                            } else {
                                echo 'Todos os produtos';
                            }
                            ?>
                        </td>
                        <td><?php foreach(($c['tiers']??[]) as $t){ echo intval($t['qty']).' '; } ?></td>
                        <td><a class="button" href="<?php echo esc_url(add_query_arg(['page'=>'bsl_root','id'=>$c['id']], admin_url('admin.php'))); ?>">Editar</a></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    public function page_settings() {
        if (!current_user_can('manage_options')) return;
        $s = $this->get_settings();
        ?>
        <div class="wrap">
            <h1>Bundle & Save — Configurações</h1>
            <?php if (isset($_GET['updated'])): ?><div class="updated notice"><p>Configurações salvas.</p></div><?php endif; ?>

            <form method="post">
                <?php wp_nonce_field('bsl_save_settings'); ?>
                <input type="hidden" name="bsl_action" value="save_settings">

                <h2 class="title">Estilo</h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Cor primária</th><td><input type="text" name="primary" value="<?php echo esc_attr($s['primary']); ?>" class="regular-text"></td></tr>
                    <tr><th scope="row">BG normal</th><td><input type="text" name="bg" value="<?php echo esc_attr($s['bg']); ?>" class="regular-text"></td></tr>
                    <tr><th scope="row">BG ativo</th><td><input type="text" name="bg_active" value="<?php echo esc_attr($s['bg_active']); ?>" class="regular-text"></td></tr>
                    <tr><th scope="row">Borda</th><td><input type="text" name="border" value="<?php echo esc_attr($s['border']); ?>" class="regular-text"></td></tr>
                    <tr><th scope="row">Raio (px)</th><td><input type="number" name="radius" value="<?php echo esc_attr($s['radius']); ?>" ></td></tr>
                    <tr><th scope="row">Sombra</th><td><label><input type="checkbox" name="shadow" <?php checked($s['shadow'],1); ?>> habilitar</label></td></tr>
                    <tr><th scope="row">Colunas (desktop)</th><td><input type="number" min="1" max="5" name="columns_desktop" value="<?php echo esc_attr($s['columns_desktop']); ?>"></td></tr>
                </table>

                <h2 class="title">Comportamento</h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row">Atualizar quantidade</th><td><label><input type="checkbox" name="update_qty" <?php checked($s['update_qty'],1); ?>> Ao clicar no tier</label></td></tr>
                    <tr><th scope="row">Atualizar texto do botão</th><td><label><input type="checkbox" name="update_cta" <?php checked($s['update_cta'],1); ?>> Usar template</label></td></tr>
                    <tr><th scope="row">Template CTA</th><td><input type="text" name="cta_template" class="regular-text" value="<?php echo esc_attr($s['cta_template']); ?>"><p class="description">Use {qty} para quantidade.</p></td></tr>
                    <tr><th scope="row">Posição (hook)</th><td>
                        <select name="position_hook">
                            <?php
                            $hooks = [
                                'woocommerce_before_add_to_cart_form'=>'Antes do formulário',
                                'woocommerce_before_add_to_cart_button'=>'Antes do botão (recomendado)',
                                'woocommerce_after_add_to_cart_button'=>'Depois do botão',
                                'woocommerce_after_add_to_cart_form'=>'Depois do formulário',
                            ];
                            foreach ($hooks as $k=>$label){
                                echo '<option value="'.esc_attr($k).'"'.selected($s['position_hook'],$k,false).'>'.esc_html($label).'</option>';
                            }
                            ?>
                        </select>
                        &nbsp; Prioridade: <input type="number" name="position_priority" value="<?php echo esc_attr($s['position_priority']); ?>" style="width:80px">
                    </td></tr>
                </table>

                <p class="submit"><button type="submit" class="button button-primary">Salvar configurações</button></p>
            </form>
        </div>
        <?php
    }

    /* =====================
     * Frontend
     * ===================== */
    public function maybe_hook_frontend() {
        if (!is_product()) return;
        global $post;
        if (!$post) return;
        $campaign = $this->find_applicable_campaign($post->ID);
        if (!$campaign) return;

        $s = $this->get_settings();
        // enqueue assets
        add_action('wp_enqueue_scripts', function() use ($s) {
            wp_register_style('bsl', plugins_url('assets/frontend.css', __FILE__), [], '1.0.0');
            wp_register_script('bsl', plugins_url('assets/frontend.js', __FILE__), [], '1.0.0', true);
            wp_enqueue_style('bsl');
            wp_enqueue_script('bsl');
            wp_localize_script('bsl', 'BSL', [
                'update_qty' => (int) $s['update_qty'],
                'update_cta' => (int) $s['update_cta'],
                'cta_template' => $s['cta_template'],
            ]);
            $css = sprintf(':root{--bsl-primary:%1$s;--bsl-bg:%2$s;--bsl-bg-active:%3$s;--bsl-border:%4$s;--bsl-radius:%5$dpx;}',
                esc_attr($s['primary']), esc_attr($s['bg']), esc_attr($s['bg_active']), esc_attr($s['border']), intval($s['radius'])
            );
            wp_add_inline_style('bsl', $css);
        });

        // render
        add_action($s['position_hook'], function() use ($campaign) {
            if ($this->rendered_once) return;
            $this->rendered_once = true;
            echo $this->render_bundle_ui($campaign);
        }, intval($s['position_priority']));
    }

    private function find_applicable_campaign($product_id) {
        $campaigns = $this->get_campaigns();
        if (empty($campaigns)) return null;
        // prioridade: produtos > categorias > all; primeira ativa vence
        $cats = wp_get_post_terms($product_id, 'product_cat', ['fields'=>'ids']);
        foreach ($campaigns as $c) {
            if (empty($c['active'])) continue;
            $scope = $c['scope'] ?? 'all';
            if ($scope === 'products' && !empty($c['product_ids']) && in_array($product_id, $c['product_ids'])) return $c;
        }
        foreach ($campaigns as $c) {
            if (empty($c['active'])) continue;
            $scope = $c['scope'] ?? 'all';
            if ($scope === 'categories' && !empty($c['category_ids']) && array_intersect($cats, $c['category_ids'])) return $c;
        }
        foreach ($campaigns as $c) {
            if (empty($c['active'])) continue;
            $scope = $c['scope'] ?? 'all';
            if ($scope === 'all') return $c;
        }
        return null;
    }

    private function render_bundle_ui($c) {
        // Sanitizar valores
        $title = esc_html($c['title'] ?? '');
        $subtitle = esc_html($c['subtitle'] ?? '');
        $tiers = $c['tiers'] ?? [];
        if (empty($tiers)) return '';
        $default = max(0, min(count($tiers)-1, intval($c['default_tier'] ?? 1)));

        ob_start(); ?>
        <div id="bsl-container" class="bs-wrap" data-campaign="<?php echo esc_attr($c['id']); ?>">
            <?php if ($title): ?><div class="bs-head"><div class="bs-title"><?php echo $title; ?></div><?php if ($subtitle): ?><div class="bs-subtitle"><?php echo $subtitle; ?></div><?php endif; ?></div><?php endif; ?>
            <div class="bs-grid" data-cols="3">
                <?php foreach ($tiers as $i=>$t):
                    $is_active = $i===$default;
                    $qty = intval($t['qty'] ?? 1);
                    $label = esc_html($t['label'] ?? ($qty.' unidades'));
                    $sublabel = esc_html($t['sublabel'] ?? '');
                    $badge = esc_html($t['badge'] ?? '');
                ?>
                <label class="bs-card <?php echo $is_active?'is-active':''; ?>" data-tier-index="<?php echo $i; ?>" data-qty="<?php echo $qty; ?>" data-discount-type="<?php echo esc_attr($t['discount_type'] ?? 'none'); ?>" data-discount-value="<?php echo esc_attr($t['discount_value'] ?? '0'); ?>" <?php echo $badge ? 'data-badge="'.esc_attr($badge).'"' : ''; ?>>
                    <input type="radio" name="bsl_tier" <?php checked($is_active,true); ?> />
                    <div class="bs-info">
                        <strong><?php echo $label; ?></strong>
                        <?php if ($sublabel): ?><em><?php echo $sublabel; ?></em><?php endif; ?>
                    </div>
                    <div class="bs-price">
                        <span class="bs-price-main">--</span>
                        <span class="bs-price-compare" aria-hidden="true"></span>
                    </div>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    /* Shortcode — renderiza a campanha aplicável do produto atual */
    public function shortcode_render($atts) {
        if ($this->rendered_once) return '';
        if (!is_product()) return '';
        global $post; if (!$post) return '';
        $c = $this->find_applicable_campaign($post->ID);
        if (!$c) return '';
        return $this->render_bundle_ui($c);
    }
}

new BSL_Plugin();
