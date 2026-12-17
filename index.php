<?php

/*
  Plugin Name: Taxonomy Chain Menu
  Plugin URI: https://pluginus.net/shop/wordpress-plugins/taxonomy-chain-menu/
  Description: Chain menu of taxonomies terms realized as chain of drop-downs. Example: [taxonomy_chain_menu post_type='product' taxonomy='product_cat' parent_id=0 exclude='36,12' watch_view='posts' show_count=1 button_title='Watch It' target='_blank' label_taxonomy='Producer|Model' label_post='Select car']
  Requires at least: WP 4.1.0
  Tested up to: WP 7.2
  Author: realmag777
  Author URI: https://pluginus.net/
  Version: 2.1.2
  Requires PHP: 7.4
  Tags: taxonomy menu, taxonomy, chain, menu, woocommerce, products, filter
  Text Domain: taxonomy-chain-menu
  Domain Path: /languages
  WC requires at least: 6.0
  WC tested up to: 11.3
  Forum URI: https://pluginus.net/support/forum/taxonomy-chain-menu/
 */

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly
}

define('TAXONOMY_CHAIN_MENU_VER', '2.1.2');

add_action('before_woocommerce_init', function () {
	if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
	}
});

//17-12-2026
class TaxonomyChainMenu {

	public $plugin_url = null;
	public static $enable_selectron23 = false;
	public $show_info = false;
	private $is_ajax_request = false;
	private $notes = [];

	public function __construct() {
		$this->plugin_url = plugin_dir_url(__FILE__);

		add_action('wp_ajax_taxonomy_chain_menu', array($this, 'get_chain_item'));
		add_action('wp_ajax_nopriv_taxonomy_chain_menu', array($this, 'get_chain_item'));

		add_action('init', function () {
			add_shortcode('pn_chain_menu', array($this, 'draw_chain_menu')); //for backward compatibility
			add_shortcode('taxonomy_chain_menu', array($this, 'draw_chain_menu'));
			load_plugin_textdomain('taxonomy-chain-menu', false, dirname(plugin_basename(__FILE__)) . '/languages');
		}, 1);

		add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
			$buttons = array_merge(['<a href="https://pluginus.net/shop/wordpress-plugins/wordpress-filter-plugins/taxonomy-chain-menu#shortcode-attributes" target="_blank">' . __('Documentation', 'taxonomy-chain-menu') . '</a>'], $links);

			if ($this->show_info) {
				$buttons[] = '<a target="_blank" style="color: red; font-weight: bold;" href="https://pluginus.net/shop/wordpress-plugins/wordpress-filter-plugins/taxonomy-chain-menu/">' . esc_html__('Go Pro!', 'taxonomy-chain-menu') . '</a>';
			}

			return $buttons;
		});
	}

	//ajax
	public function get_chain_item() {
		$this->is_ajax_request = true;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only request of the front chain, values are sanitized below
		$request = $this->sanitize_request_data($_REQUEST);
		// keys the front script always sends; a hand-made request may miss any of them
		$request = array_merge([
			'type' => '',
			'watch_view' => 'posts',
			'taxonomy' => 'category',
			'post_type' => 'post',
			'term_id' => 0
				], $request);
		$res = '';

		// A visitor may walk only what a chain on the site can show (see is_request_allowed())
		if ($this->is_request_allowed($request)) {
			$childs = [];

			if (!$this->is_public_pair($request['post_type'], $request['taxonomy'])) {
				$request['type'] = 'taxonomy';
			}

			if ($request['type'] === 'taxonomy') {
				$childs = $this->get_terms($request);
			}

			if (!empty($childs)) {
				$res = $this->generate_tax_select($request);
			} else {
				if ($request['watch_view'] !== 'none') {
					if ($request['watch_view'] === 'terms') {
						$res = get_term_link(intval($request['term_id']), $request['taxonomy']);
						// no such term: the answer is empty, not an error object
						$res = is_string($res) ? esc_url_raw($res) : '';
					} else {
						$res = $this->generate_post_select($request);
					}
				}
			}
		}

		nocache_headers();
		header('X-Content-Type-Options: nosniff');
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built by draw_select() with every value escaped, or a URL passed through esc_url_raw()
		die($res);
	}

	//shortcode
	public function draw_chain_menu($args) {
		add_action('wp_footer', function () {

			if (self::$enable_selectron23) {
				wp_enqueue_style('taxonomy-chain-menu-selectron23', $this->plugin_url . 'assets/css/selectron23.css', [], TAXONOMY_CHAIN_MENU_VER);
				wp_register_script('taxonomy-chain-menu-selectron23', $this->plugin_url . 'assets/js/selectron23.js', [], TAXONOMY_CHAIN_MENU_VER);
				wp_register_script('taxonomy-chain-menu-reflector', $this->plugin_url . 'assets/js/reflector.js', ['taxonomy-chain-menu-selectron23'], TAXONOMY_CHAIN_MENU_VER);
				wp_enqueue_style('taxonomy-chain-menu', $this->plugin_url . 'assets/css/styles.css', [], TAXONOMY_CHAIN_MENU_VER);
				wp_register_script('taxonomy-chain-menu', $this->plugin_url . 'assets/js/general.js', ['taxonomy-chain-menu-reflector'], TAXONOMY_CHAIN_MENU_VER);
			} else {
				wp_enqueue_style('taxonomy-chain-menu', $this->plugin_url . 'assets/css/styles.css', [], TAXONOMY_CHAIN_MENU_VER);
				wp_register_script('taxonomy-chain-menu', $this->plugin_url . 'assets/js/general.js', [], TAXONOMY_CHAIN_MENU_VER);
			}

			wp_localize_script('taxonomy-chain-menu', 'taxonomy_chain_menu', array(
				'ajax_url' => admin_url('admin-ajax.php'),
				'plugin_uri' => $this->plugin_url,
				'loader' => apply_filters('taxonomy-chain-menu-loader', $this->plugin_url . 'assets/img/ajax-loader.gif')
			));

			wp_enqueue_script('taxonomy-chain-menu');
		}, 1);

		//+++

		if (empty($args)) {
			$args = [];
		}

		foreach (['taxonomy', 'post_type', 'post_slug', 'exclude', 'include', 'include_top', 'watch_view', 'posts_order_meta_key', 'show_count', 'max_posts_count'] as $key) {
			if (isset($args[$key])) {
				$args[$key] = sanitize_text_field(is_scalar($args[$key]) ? (string) $args[$key] : '');
			}
		}

		$this->notes = [];

		$args['term_id'] = 0;
		if (isset($args['parent_id'])) {
			$args['term_id'] = intval($args['parent_id']);
		}

		$label_taxonomy = '';
		if (isset($args['label_taxonomy'])) {
			$label_taxonomy = $this->filter_label($args['label_taxonomy'], $args);
		}

		$label_post = __('Select post', 'taxonomy-chain-menu');
		if (isset($args['label_post'])) {
			$label_post = $this->filter_label($args['label_post'], $args, $label_post);
			// the resolved text is what generate_post_select() prints on the ready_chain path
			$args['label_post'] = $label_post;
		}

		$button_title = __('GO!', 'taxonomy-chain-menu');
		if (isset($args['button_title'])) {
			$button_title = $this->filter_label($args['button_title'], $args, $button_title);
		}

		$watch_view = isset($args['watch_view']) && !empty($args['watch_view']) ? $args['watch_view'] : 'posts';

		if (!$this->show_info) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public link parameter that pre-selects the chain (read only)
			if (isset($_GET['ready_chain']) && is_string($_GET['ready_chain'])) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$args['ready_chain'] = sanitize_textarea_field(wp_unslash($_GET['ready_chain']));
			}
		}

		if (isset($args['ready_chain'])) {
			$args['ready_chain'] = $this->normalize_ready_chain($args['ready_chain']);
		}

		$post_type = 'post';
		//old attribute for compatibility, changed to post_type in docs
		if (isset($args['post_slug'])) {
			$post_type = $args['post_slug'];
		}

		if (isset($args['post_type'])) {
			$post_type = $args['post_type'];
		}

		$args['post_type'] = $post_type;

		if (!isset($args['taxonomy'])) {
			$args['taxonomy'] = 'category';
		}

		$fields = [
			'taxonomy' => $args['taxonomy'],
			'exclude' => isset($args['exclude']) ? $args['exclude'] : '',
			'include' => isset($args['include']) ? $args['include'] : '',
			'include_top' => isset($args['include_top']) ? $args['include_top'] : '',
			'show-count' => isset($args['show_count']) ? $args['show_count'] : 0,
			'post-type' => $post_type,
			'watch-view' => $watch_view,
			'label-taxonomy' => $label_taxonomy,
			'label-post' => $label_post,
			'button-title' => $button_title,
			'target' => isset($args['target']) && !$this->show_info ? $args['target'] : '_self',
			'chain_id' => isset($args['chain_id']) ? $args['chain_id'] : '',
			'connect-table' => isset($args['connect_table']) ? $args['connect_table'] : '',
			'ready-chain' => isset($args['ready_chain']) && !$this->show_info ? $args['ready_chain'] : '',
			'do-filter' => isset($args['do_filter']) ? $args['do_filter'] : '',
			'select_wrapper' => isset($args['select_wrapper']) && !$this->show_info ? $args['select_wrapper'] : '',
			'selectron23_max_open_height' => isset($args['selectron23_max_open_height']) ? $args['selectron23_max_open_height'] : '',
			'select-width' => isset($args['select_width']) ? $args['select_width'] : '',
			'max_posts_count' => isset($args['max_posts_count']) ? $args['max_posts_count'] : '',
			'posts-orderby' => isset($args['posts_orderby']) ? $args['posts_orderby'] : 'title',
			'posts-order' => isset($args['posts_order']) ? $args['posts_order'] : 'ASC',
			'posts_order_meta_key' => isset($args['posts_order_meta_key']) ? $args['posts_order_meta_key'] : ''
		];

		$taxonomies = get_object_taxonomies($fields['post-type']);
		if (!in_array($fields['taxonomy'], $taxonomies)) {
			// returned, not echoed: an echo inside a shortcode breaks the answer of the editor when the post is saved
			return '<div class="taxonomy-chain-menu-notice">' . esc_html__('Taxonomy Chain Menu: select right pair of post type and its taxonomy!', 'taxonomy-chain-menu') . '</div>';
		}

		// A post type or a taxonomy that is not public is shown only when the shortcode was written by people who manage
		// the site's content (see is_trusted_source()), not by a Contributor in his own post
		if (!$this->is_public_pair($fields['post-type'], $fields['taxonomy']) && !$this->is_trusted_source([$fields['taxonomy']], $this->chain_key($args))) {
			$this->notes[] = 'the post type or the taxonomy is not public and this shortcode was not found in a page, widget or template of a site manager (filter taxonomy_chain_menu_is_trusted_source)';
			return $this->manager_notes() . '<div class="taxonomy-chain-menu-notice">' . esc_html__('Taxonomy Chain Menu: select right pair of post type and its taxonomy!', 'taxonomy-chain-menu') . '</div>';
		}

		// the same for sorting by a protected (underscore) meta key
		if (is_string($fields['posts_order_meta_key']) && $fields['posts_order_meta_key'] !== '' && is_protected_meta($fields['posts_order_meta_key'], 'post') && !$this->is_trusted_source([$fields['posts_order_meta_key']], $this->chain_key($args))) {
			$this->notes[] = 'sorting by the protected key was switched off: this shortcode was not found in a page, widget or template of a site manager';
			$fields['posts_order_meta_key'] = '';
			$args['posts_order_meta_key'] = '';
		}

		// the top of this chain and the proof for the AJAX handler that these values were set by the site, not by the visitor
		$fields['root'] = intval($args['term_id']);
		$fields['sig'] = $this->sign_request($fields['post-type'], $fields['taxonomy'], $fields['posts_order_meta_key'], $fields['watch-view'], $fields['exclude'], $fields['include'], $fields['include_top'], $fields['root'], $fields['show-count'], $fields['max_posts_count']);

		$html = "<div class='taxonomy-chain-menu'";

		foreach ($fields as $key => $value) {
			$value = is_scalar($value) ? (string) $value : '';
			// labels keep esc_html (no double encoding, as before); values the AJAX handler compares are kept character for character
			$value = in_array($key, ['taxonomy', 'post-type', 'exclude', 'include', 'include_top', 'watch-view', 'posts_order_meta_key', 'show-count', 'max_posts_count', 'root', 'sig'], true) ? $this->attr($value) : esc_html($value);
			$html .= " data-{$key}='{$value}'";
		}

		if (isset($args['select_wrapper']) AND $args['select_wrapper'] === 'selectron23') {
			$html .= " style='display: none;'";
			//flag to include reflector and selectron23 js scripts
			self::$enable_selectron23 = true;
		}

		$label_before = '';
		if (isset($args['label_before'])) {
			$label_before = (string) $this->filter_label($args['label_before'], $args, '');
			// text typed into the attribute: simple formatting is welcome, scripts and event handlers are not.
			// What an allowed label filter of the site returned is the site's own markup and is printed as it is.
			if ($label_before === (string) $args['label_before']) {
				$label_before = wp_kses_post($label_before);
			}
		}

		$html = $this->manager_notes() . $html;


		$html .= ">{$label_before}";

		if (!$this->show_info) {
			if (isset($args['ready_chain']) && !empty($args['ready_chain'])) {
				$ready_chain = explode(',', $args['ready_chain']);
				$parent_id = $args['term_id'];
				$counter = 0;
				foreach ($ready_chain as $chain_value) {
					if (is_numeric($chain_value)) {
						$args['count_of_selects'] = $counter++;
						$html .= $this->generate_tax_select($args, intval($chain_value));
						$parent_id = intval($chain_value);
						$args['term_id'] = $parent_id;
					} else {

						preg_match('/[0-9]+/', $chain_value, $matches);

						if (isset($matches[0])) {
							$id = intval($matches[0]);

							if ($watch_view === 'posts') {
								$html .= $this->generate_post_select($args, $id);
							}
						} else {
							//$html .= __('wrong button syntax', 'taxonomy-chain-menu');
						}
					}
				}

				if (strpos($html, '<select') === false) {
					$args['term_id'] = isset($args['parent_id']) ? intval($args['parent_id']) : 0;
					$html .= $this->generate_tax_select($args);
				}
			} else {
				$html .= $this->generate_tax_select($args);
			}
		} else {
			$html .= $this->generate_tax_select($args);
		}


		$html .= '</div>';

		return $html;
	}

	private function generate_tax_select($args, $selected = 0) {
		$terms = $this->get_terms($args);

		if (!empty($terms)) {

			$label = __('Select category', 'taxonomy-chain-menu');

			if (isset($args['label_taxonomy']) && !empty($args['label_taxonomy'])) {
				if (!$this->show_info) {
					$labels = explode('|', (string) $this->filter_label($args['label_taxonomy'], $args, $label));

					$count_of_selects = 0;

					if (isset($args['count_of_selects'])) {
						$count_of_selects = intval($args['count_of_selects']);
					}

					if (isset($labels[$count_of_selects])) {
						$label = $labels[$count_of_selects];
					}
				} else {
					$label = (string) $this->filter_label($args['label_taxonomy'], $args, $label);
				}
			}

			if (!isset($args['taxonomy'])) {
				$args['taxonomy'] = 'category';
			}


			//++++++++++++++++++++++++++++++++++++++++++++++++++++++++++++

			$data = [
				'css_class' => 'taxonomy-chain-menu-taxonomy',
				'data-fields' => [
					'type' => 'taxonomy',
				//'term-link' => isset($args['term_id']) && $args['term_id'] > 0 ? get_term_link(intval($args['term_id']), $args['taxonomy']) : ''
				],
				'label' => $label,
				'options' => [],
				'options_fields' => []
			];

			$options = [
				0 => $label
			];

			foreach ($terms as $t) {
				$option = $t['name'];

				if (isset($args['show_count']) && intval($args['show_count'])) {
					$option .= " ({$t['count']})";
				}

				$options[$t['term_id']] = $option;

				if (intval($t['term_id']) > 0) {
					$term_object = get_term(intval($t['term_id']), $args['taxonomy']);
					$data['options_fields'][$t['term_id']]['slug'] = ($term_object instanceof WP_Term) ? $term_object->slug : '';
				}

				if (isset($args['watch_view']) && $args['watch_view'] === 'terms') {
					$term_link = get_term_link(intval($t['term_id']), $args['taxonomy']);
					$data['options_fields'][$t['term_id']]['link'] = is_string($term_link) ? $term_link : '';
					$data['options_fields'][$t['term_id']]['child-count'] = wp_count_terms(array(
						'taxonomy' => $args['taxonomy'],
						'hide_empty' => true,
						'parent' => intval($t['term_id'])
					));
				}
			}

			$data['options'] = $options;
			$parent_id = 0;
			if (isset($args['parent_id'])) {
				$parent_id = intval($args['parent_id']);
			}
			if (isset($args['term_id'])) {
				$parent_id = intval($args['term_id']);
			}

			$chain_id = '';
			if (isset($args['chain_id'])) {
				$chain_id = $args['chain_id'];
			}
			return $this->draw_select($data, $selected, $args['taxonomy'], $parent_id, $chain_id);
		}

		return '';
	}

	private function generate_post_select($args, $selected = '') {
		$posts_per_page = -1;
		if (isset($args['max_posts_count'])) {
			$posts_per_page = intval($args['max_posts_count']);
		}

		$posts_orderby = 'title'; //see also: meta_value_num, meta_value
		if (isset($args['posts_orderby']) AND !empty($args['posts_orderby']) AND is_string($args['posts_orderby'])) {
			// sorting words as documented (title, id, date, meta_value, meta_value_num ...), several may be given
			$posts_orderby = trim(preg_replace('/[^a-zA-Z_ ]/', '', $args['posts_orderby']));
		}

		$posts_order = 'ASC';
		if (isset($args['posts_order']) AND !empty($args['posts_order']) AND is_string($args['posts_order'])) {
			$posts_order = strtoupper($args['posts_order']) === 'DESC' ? 'DESC' : 'ASC';
		}

		//+++

		$posts_args = [
			'posts_per_page' => $posts_per_page,
			'orderby' => $posts_orderby,
			'order' => $posts_order,
			'post_type' => isset($args['post_type']) ? $args['post_type'] : '',
			'tax_query' => array(
				'relation' => 'AND',
				array(
					'taxonomy' => isset($args['taxonomy']) ? $args['taxonomy'] : 'category',
					'field' => 'term_id',
					'terms' => isset($args['term_id']) ? intval($args['term_id']) : 0
				)
			)
		];

		//for order by meta key
		if (isset($args['posts_order_meta_key']) AND !empty($args['posts_order_meta_key']) AND is_string($args['posts_order_meta_key'])) {
			// in an AJAX request the sorting key is taken only with the signature the shortcode printed for it
			if (!$this->is_ajax_request || $this->is_signed($args)) {
				$posts_args['meta_key'] = $args['posts_order_meta_key'];
			}
		}

		$posts = get_posts($posts_args);

		$label = isset($args['label_post']) ? $args['label_post'] : __('Select post', 'taxonomy-chain-menu');

		if (!empty($posts)) {
			$data = [
				'css_class' => 'taxonomy-chain-menu-post',
				'data-fields' => [
					'type' => 'post'
				],
				'label' => $label,
				'options' => [0 => $label],
				'options_fields' => []
			];

			foreach ($posts as $post) {
				$data['options'][get_permalink($post->ID)] = $post->post_title;
				if ($selected === $post->ID) {
					$selected = get_permalink($post->ID);
				}

				$data['options_fields'][get_permalink($post->ID)] = [
					'post-id' => $post->ID
				];
			}

			$chain_id = '';
			if (isset($args['chain_id'])) {
				$chain_id = $args['chain_id'];
			}

			return $this->draw_select($data, $selected, 'is_post', 0, $chain_id);
		}


		return '';
	}

	private function get_terms($args) {

		$parent_id = isset($args['term_id']) ? intval($args['term_id']) : 0;

		$exclude = [];

		if (isset($args['exclude'])) {
			if (is_string($args['exclude']) && !empty($args['exclude'])) {
				$exclude = array_map(function ($term_id) {
					return intval($term_id);
				}, explode(',', $args['exclude']));
			}
		}


		$include = [];

		if (isset($args['include'])) {
			if (is_string($args['include']) && !empty($args['include'])) {
				$include = array_map(function ($term_id) {
					return intval($term_id);
				}, explode(',', $args['include']));
			}
		}


		$include_top = [];

		if ($parent_id === 0) {
			if (isset($args['include_top']) AND !empty($args['include_top'])) {
				if (is_string($args['include_top']) && !empty($args['include_top'])) {
					$include_top = array_map(function ($term_id) {
						return intval($term_id);
					}, explode(',', $args['include_top']));
				}

				$include = $include_top;
			}
		}

		//***

		$cats_objects = get_categories(array(
			'orderby' => 'name',
			'order' => 'ASC',
			'style' => 'list',
			'show_count' => isset($args['show_count']) ? intval($args['show_count']) : 0,
			'hide_empty' => 1,
			'use_desc_for_title' => 1,
			'parent' => $parent_id,
			'hierarchical' => true,
			'title_li' => '',
			'show_option_none' => '',
			'number' => NULL,
			'echo' => 0,
			'depth' => 0,
			'current_category' => 0,
			'pad_counts' => 0,
			'exclude' => $exclude,
			'include' => $include,
			'taxonomy' => isset($args['taxonomy']) && !empty($args['taxonomy']) ? $args['taxonomy'] : 'category',
			'walker' => 'Walker_Category'
		));

		$cats = [];

		if (!empty($cats_objects)) {
			foreach ($cats_objects as $t) {
				if (is_object($t)) {
					$cats[$t->term_id] = [];
					$cats[$t->term_id]['term_id'] = $t->term_id;
					$cats[$t->term_id]['name'] = $t->name;
					$cats[$t->term_id]['count'] = $t->count;
				}
			}
		}

		return $cats;
	}

	private function draw_select($data, $selected = 0, $taxonomy = '', $parent_id = 0, $chain_id = '') {
		$select = '<select';

		if (isset($data['css_class'])) {
			$select .= " class='{$data['css_class']}'";
		}

		if (isset($data['data-fields']) && !empty($data['data-fields'])) {
			foreach ($data['data-fields'] as $key => $value) {
				$select .= ' data-' . sanitize_key($key) . "='" . $this->attr($value) . "'";
			}
		}

		$select .= '>';

		if (!empty($data['options'])) {
			foreach ($data['options'] as $value => $label) {
				$sel = (strval($selected) === strval($value)) ? 'selected' : '';
				$text = '';
				$img = '';

				if ($taxonomy === 'is_post') {
					$post_id = 0;
					if (isset($data['options_fields'][$value]['post-id'])) {
						$post_id = intval($data['options_fields'][$value]['post-id']);
					}
					$option_data = apply_filters('taxonomy-chain-menu-option-data', $post_id, $taxonomy, 0, $chain_id);
				} else {
					$option_data = apply_filters('taxonomy-chain-menu-option-data', $value, $taxonomy, $parent_id, $chain_id);
				}

				if (is_array($option_data) && isset($option_data['text'])) {
					// plain text, as in the documentation example
					$text = $this->plain_text($option_data['text']);
				}

				if (is_array($option_data) && isset($option_data['img']) && is_string($option_data['img'])) {
					// an address: decoded once (it may arrive already escaped), cleaned, quotes can never end the attribute
					$img = esc_url_raw(html_entity_decode($option_data['img'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
					$img = $this->attr(str_replace(["'", '"', '<', '>'], ['%27', '%22', '%3C', '%3E'], $img));
				}

				$select .= "<option {$sel} data-text='{$text}' data-img='{$img}' value='" . $this->attr($value) . "'";

				if (isset($data['options_fields'][$value]) && !empty($data['options_fields'][$value])) {
					foreach ($data['options_fields'][$value] as $k => $v) {
						$select .= ' data-' . sanitize_key($k) . "='" . $this->attr($v) . "'";
					}
				}

				$select .= '>' . $this->plain_text($label) . '</option>';
			}
		}

		$select .= '</select>';
		return $select;
	}

	private function filter_label($label, $args, $default = '') {
		// Labels that arrive with an AJAX request are plain text, filters are resolved for shortcode attributes only
		if ($this->is_ajax_request) {
			return $label;
		}

		$res = $label;

		if (is_string($res) && substr($res, 0, 12) === 'call_filter_') {
			$hook = substr($res, 12);

			// 'call_filter_' runs a hook of the site, so it is honoured only for a label filter of the site
			// written into the shortcode by people who manage the site (see can_call_label_filter())
			if (!$this->can_call_label_filter($hook, $label, $args)) {
				$this->notes[] = 'the label filter "' . $hook . '" was not called: list it with the filter taxonomy_chain_menu_label_filters';
				return $default;
			}

			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the hook name is the site owner's own, documented feature
			$res = apply_filters($hook, $args);
			if (is_array($res) || is_object($res)) {
				$res = $label;
			}
		}

		return $res;
	}

	/**
	 * May the label 'call_filter_<hook>' of the shortcode being drawn run its hook?
	 *
	 * 1. A hook listed by the site through the filter 'taxonomy_chain_menu_label_filters' is always called.
	 * 2. Otherwise the hook must look like a label filter (is_label_hook()) and the text 'call_filter_<hook>' must stand
	 *    in a place only the site's managers write to (is_trusted_source()).
	 * The answer can be changed with the filter 'taxonomy_chain_menu_allow_label_filter'.
	 */
	private function can_call_label_filter($hook, $label, $args) {
		static $answers = [];

		if (!is_string($hook) || $hook === '') {
			return false;
		}

		$post = get_post();
		$key = $hook . '|' . (($post instanceof WP_Post) ? $post->ID : 0);

		if (!isset($answers[$key])) {
			$listed = apply_filters('taxonomy_chain_menu_label_filters', []);

			if (is_array($listed) && in_array($hook, $listed, true)) {
				$allowed = true;
			} else {
				$allowed = $this->is_label_hook($hook) && $this->is_trusted_source([$label]);
			}

			$answers[$key] = (bool) apply_filters('taxonomy_chain_menu_allow_label_filter', $allowed, $hook, $args, $post);
		}

		return $answers[$key];
	}

	/**
	 * A label filter is a filter the site added for this plugin: it has callbacks, each takes one argument,
	 * none of them belongs to WordPress core, and the hook is not an action of the request, a scheduled job,
	 * a plugin (de)activation, an AJAX or an admin entry point.
	 */
	private function is_label_hook($hook) {
		global $wp_filter;

		if (!isset($wp_filter[$hook]) || empty($wp_filter[$hook]->callbacks)) {
			return false;
		}

		if (did_action($hook) || preg_match('/^(activate_|deactivate_|uninstall_|wp_ajax_|admin_post_|admin_|load-|shutdown$|wp_footer$|wp_head$)/', $hook)) {
			return false;
		}

		foreach ((array) _get_cron_array() as $jobs) {
			if (is_array($jobs) && isset($jobs[$hook])) {
				return false;
			}
		}

		$core = [];
		foreach ([ABSPATH . WPINC, ABSPATH . 'wp-admin'] as $dir) {
			$core[] = trailingslashit(wp_normalize_path($dir));
			$real = realpath($dir);
			if ($real) {
				$core[] = trailingslashit(wp_normalize_path($real));
			}
		}

		foreach ($wp_filter[$hook]->callbacks as $callbacks) {
			foreach ($callbacks as $callback) {
				if (intval($callback['accepted_args']) > 1) {
					return false;
				}

				try {
					$function = $callback['function'];
					if (is_string($function) && strpos($function, '::') !== false) {
						$function = explode('::', $function, 2);
					}

					if (is_array($function)) {
						$reflection = new ReflectionMethod($function[0], $function[1]);
					} elseif (is_object($function) && !($function instanceof Closure)) {
						$reflection = new ReflectionMethod($function, '__invoke');
					} else {
						$reflection = new ReflectionFunction($function);
					}

					$file = $reflection->getFileName();
				} catch (Throwable $e) {
					// a callback that cannot be inspected is not taken for a label filter
					return false;
				}

				// internal PHP functions have no file
				if ($file === false) {
					return false;
				}

				$file = wp_normalize_path($file);
				foreach ($core as $dir) {
					if (strpos($file, $dir) === 0) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Was the shortcode being drawn written by people who manage the site's content?
	 * Who wrote a shortcode cannot be asked, so the question is where its text stands. $needles (for example
	 * 'call_filter_chain1', or the name of a taxonomy that is not public) must all be found, next to the shortcode name,
	 * in one of the places that only users with the right to edit other people's posts or the theme can write to:
	 *  - the content or the custom fields (page builders keep their content there) of the current post or page,
	 *    when its author can edit other people's posts; a revision is judged by its parent;
	 *  - a widget (block, text, custom HTML);
	 *  - a synced pattern, a block template or a template part saved by such a user.
	 * A post of a Contributor or an Author, and a pattern of an Author put into somebody's page, are not such places.
	 * For a shortcode called from PHP code use the filter 'taxonomy_chain_menu_is_trusted_source'
	 * (or 'taxonomy_chain_menu_label_filters' for label filters).
	 */
	private function is_trusted_source($needles, $chain = null) {
		static $answers = [];

		$needles = array_values(array_filter(array_map('strval', (array) $needles), 'strlen'));
		if (empty($needles)) {
			return false;
		}

		$post = get_post();
		if ($post instanceof WP_Post && $post->post_type === 'revision' && $post->post_parent) {
			$post = get_post($post->post_parent);
		}

		$key = md5(implode('|', $needles) . '|' . (string) $chain . '|' . (($post instanceof WP_Post) ? $post->ID : 0));
		if (isset($answers[$key])) {
			return $answers[$key];
		}

		$has = function ($text) use ($needles, $chain) {
			if (!is_string($text) || strpos($text, 'chain_menu') === false) {
				return false;
			}

			foreach ($needles as $needle) {
				// the whole word: 'call_filter_chain1' is not found inside 'call_filter_chain1-post'
				if (!preg_match('/' . preg_quote($needle, '/') . '(?![A-Za-z0-9_.\/-])/', $text)) {
					return false;
				}
			}

			if ($chain === null) {
				return true;
			}

			// the text must hold a shortcode of the very same chain (page builders keep it with escaped quotes)
			foreach ([$text, stripslashes($text)] as $variant) {
				if (preg_match_all('/' . get_shortcode_regex(['taxonomy_chain_menu', 'pn_chain_menu']) . '/', $variant, $found, PREG_SET_ORDER)) {
					foreach ($found as $shortcode) {
						$atts = shortcode_parse_atts($shortcode[3]);
						if (is_array($atts) && $this->chain_key($atts) === $chain) {
							return true;
						}
					}
				}
			}

			return false;
		};

		// a user who exists and may edit other people's posts
		$is_manager = function ($user_id) {
			$user_id = intval($user_id);
			return $user_id > 0 && get_userdata($user_id) && user_can($user_id, 'edit_others_posts');
		};

		$trusted = false;

		if ($post instanceof WP_Post && $is_manager($post->post_author)) {
			if ($has($post->post_content)) {
				$trusted = true;
			} else {
				foreach ((array) get_post_meta($post->ID) as $meta_key => $values) {
					// caches of embedded pages hold other people's text
					if (strpos((string) $meta_key, '_oembed_') === 0) {
						continue;
					}

					foreach ((array) $values as $value) {
						if ($has($value)) {
							$trusted = true;
							break 2;
						}
					}
				}
			}
		}

		if (!$trusted) {
			foreach (['widget_block', 'widget_text', 'widget_custom_html'] as $option) {
				$widgets = get_option($option);
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- read-only search in the saved widgets
				if (is_array($widgets) && $has(serialize($widgets))) {
					$trusted = true;
					break;
				}
			}
		}

		if (!$trusted) {
			$blocks = get_posts([
				'post_type' => ['wp_block', 'wp_template', 'wp_template_part'],
				'post_status' => 'publish',
				'numberposts' => -1,
				's' => $needles[0],
				'sentence' => true
			]);

			foreach ($blocks as $block) {
				if ($is_manager($block->post_author) && $has($block->post_content)) {
					$trusted = true;
					break;
				}
			}
		}

		$answers[$key] = (bool) apply_filters('taxonomy_chain_menu_is_trusted_source', $trusted, $needles, $post);
		return $answers[$key];
	}

	// What makes two shortcodes the same chain: compared between the shortcode being drawn and the ones found in trusted text
	private function chain_key($atts) {
		$get = function ($key, $default = '') use ($atts) {
			return isset($atts[$key]) && is_scalar($atts[$key]) ? sanitize_text_field((string) $atts[$key]) : $default;
		};

		$watch_view = $get('watch_view');

		return implode('|', [
			$get('post_type', $get('post_slug', 'post')),
			$get('taxonomy', 'category'),
			intval($get('parent_id', 0)),
			$get('exclude'),
			$get('include'),
			$get('include_top'),
			$watch_view === '' ? 'posts' : $watch_view,
			$get('posts_order_meta_key'),
			intval($get('show_count', 0)),
			$get('max_posts_count')
		]);
	}

	// Why something of the shortcode was switched off: an HTML comment, for administrators only
	private function manager_notes() {
		if (empty($this->notes) || !current_user_can('manage_options')) {
			return '';
		}

		$out = '';
		foreach (array_unique($this->notes) as $note) {
			$out .= '<!-- Taxonomy Chain Menu: ' . esc_html(str_replace('--', '- -', $note)) . ' -->';
		}

		$this->notes = [];
		return $out;
	}

	// Text for an <option> or a data attribute: entities decoded once, tags removed, then encoded again.
	// Encoding is done with double encoding on: a value that was stored entity-encoded stays text
	// even for a script that reads it back from the page and prints it as HTML.
	private function plain_text($value) {
		$value = is_scalar($value) ? (string) $value : '';
		$value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		// whole tags go away; a "<" that could still open a tag gets a space after it ("a<b" stays readable, "I <3 NY" is untouched)
		$value = preg_replace('/<\/?[a-zA-Z][^<>]*>/', '', $value);
		$value = preg_replace('/<(?=[a-zA-Z\/!?])/', '< ', (string) $value);
		return _wp_specialchars(trim((string) $value), ENT_QUOTES, false, true);
	}

	// Value of an attribute printed in quotes, kept character for character
	private function attr($value) {
		return _wp_specialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES, false, true);
	}

	// ready_chain is a list of term ids with an optional post(<id>) at the end; nothing else is kept
	private function normalize_ready_chain($value) {
		if (!is_string($value) || $value === '') {
			return '';
		}

		$max = max(1, intval(apply_filters('taxonomy_chain_menu_max_ready_chain', 20)));
		$items = [];
		foreach (explode(',', $value) as $item) {
			$item = trim($item);
			if (preg_match('/^[0-9]+$/', $item)) {
				$items[] = $item;
			} elseif (preg_match('/[0-9]+/', $item, $m)) {
				$items[] = 'post(' . $m[0] . ')';
			}

			// a chain deeper than this does not exist; the ceiling keeps a long URL from printing thousands of drop-downs
			if (count($items) >= $max) {
				break;
			}
		}

		return implode(',', $items);
	}

	private function is_public_pair($post_type, $taxonomy) {
		$taxonomy_object = get_taxonomy((string) $taxonomy);
		return is_post_type_viewable((string) $post_type) && $taxonomy_object && $taxonomy_object->public;
	}

	// The values of a chain the visitor must not change, bound to this site
	private function sign_request($post_type, $taxonomy, $meta_key, $watch_view, $exclude, $include, $include_top, $root, $show_count, $max_posts_count) {
		$values = [get_current_blog_id(), $post_type, $taxonomy, $meta_key, $watch_view, $exclude, $include, $include_top, intval($root), $show_count, $max_posts_count];
		// compared with values that went through the page and back: the same cleaning on both sides
		$values = array_map(function ($value) {
			return sanitize_text_field(is_scalar($value) ? (string) $value : '');
		}, $values);

		return wp_hash('taxonomy-chain-menu|' . implode('|', $values));
	}

	private function is_signed($request) {
		if (!isset($request['sig']) || !is_string($request['sig']) || $request['sig'] === '') {
			return false;
		}

		$get = function ($key) use ($request) {
			return isset($request[$key]) && is_scalar($request[$key]) ? (string) $request[$key] : '';
		};

		return hash_equals($this->sign_request($get('post_type'), $get('taxonomy'), $get('posts_order_meta_key'), $get('watch_view'), $get('exclude'), $get('include'), $get('include_top'), $get('root'), $get('show_count'), $get('max_posts_count')), $request['sig']);
	}

	/**
	 * What the public AJAX handler answers about.
	 * The pair post type + taxonomy must exist and belong together (the same rule as in the shortcode).
	 * A viewable post type with a public taxonomy is public anyway. Anything else is answered only with the signature
	 * the shortcode printed for exactly this chain, and only inside the part of the taxonomy that chain shows.
	 */
	private function is_request_allowed($request) {
		$post_type = (string) $request['post_type'];
		$taxonomy = (string) $request['taxonomy'];

		if (!post_type_exists($post_type) || !taxonomy_exists($taxonomy)) {
			return false;
		}

		if (!in_array($taxonomy, get_object_taxonomies($post_type), true)) {
			return false;
		}

		if ($this->is_public_pair($post_type, $taxonomy)) {
			return true;
		}

		if (!$this->is_signed($request)) {
			return false;
		}

		$term_id = intval($request['term_id']);
		$root = isset($request['root']) ? intval($request['root']) : 0;

		if ($root > 0 && $term_id !== $root && !term_is_ancestor_of($root, $term_id, $taxonomy)) {
			return false;
		}

		if ($term_id > 0) {
			$list = function ($key) use ($request) {
				return isset($request[$key]) ? array_filter(array_map('intval', explode(',', (string) $request[$key]))) : [];
			};

			$ancestors = array_map('intval', get_ancestors($term_id, $taxonomy, 'taxonomy'));

			// an excluded term hides everything below it
			if (array_intersect(array_merge([$term_id], $ancestors), $list('exclude'))) {
				return false;
			}

			// with include lists the chain shows only listed terms: only they can be opened
			$include = $list('include');
			$include_top = $root === 0 ? $list('include_top') : [];
			$is_top = empty($ancestors);

			if (!empty($include_top) && !in_array($is_top ? $term_id : end($ancestors), $include_top, true)) {
				return false;
			}

			if (!empty($include) && $term_id !== $root && !in_array($term_id, $include, true) && !($is_top && in_array($term_id, $include_top, true))) {
				return false;
			}
		}

		return true;
	}

	//normalize data keys and sanitize values from frontend
	private function sanitize_request_data($request_data) {
		$res = [];

		if (!empty($request_data)) {
			foreach ($request_data as $key => $value) {
				//$key = preg_replace('/([A-Z])/', '_$0', $key);//in js
				$res[strtolower($key)] = is_scalar($value) ? sanitize_textarea_field(wp_unslash((string) $value)) : '';
			}
		}

		return $res;
	}
}

new TaxonomyChainMenu();

