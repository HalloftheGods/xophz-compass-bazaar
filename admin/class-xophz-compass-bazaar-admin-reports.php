<?php

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       http://example.com
 * @since      1.0.0
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/admin
 */

/**
 * The admin-specific functionality of the plugin.
 *
 * Defines the plugin name, version, and two examples hooks for how to
 * enqueue the admin-specific stylesheet and JavaScript.
 *
 * @package    Xophz_Compass_Bazaar
 * @subpackage Xophz_Compass_Bazaar/admin
 * @author     Your Name <email@example.com>
 */

class Xophz_Compass_Bazaar_Admin_Reports{
  /**
   * Load required WooCommerce report classes.
   */
  private function load_wc_dependencies() {
    if ( function_exists( 'WC' ) ) {
      include_once( WC()->plugin_path() . '/includes/admin/reports/class-wc-admin-report.php' );
      include_once( WC()->plugin_path() . '/includes/admin/reports/class-wc-report-sales-by-date.php' );
      include_once( WC()->plugin_path() . '/includes/admin/class-wc-admin-reports.php' );
    }
  }

  /**
  * The ID of this plugin.
  *
  * @since    1.0.0
  * @access   private
  * @var      string    $plugin_name    The ID of this plugin.
  */
  private $plugin_name;

  /**
  * The version of this plugin.
  *
  * @since    1.0.0
  * @access   private
  * @var      string    $version    The current version of this plugin.
  */
  private $version;

  public  $action_hooks = [
    'wp_ajax_get_report'          => 'getReport',
    'wp_ajax_get_reports'         => 'getReports',
    'wp_ajax_get_sales_sparkline' => 'getSalesSparkline',
    'wp_ajax_get_total_orders'    => 'getTotalOrders',
    'wp_ajax_get_total_sales'     => 'getTotalSales',
    'wp_ajax_get_total_users'     => 'getTotalUsers',
    'wp_ajax_get_total_views'     => 'getTotalViews',
  ];

  /**
  * Initialize the class and set its properties.
  *
  * @since    1.0.0
  * @param    string    $plugin_name  The name of this plugin.
  * @param    string    $version      The version of this plugin.
  */
  public function __construct( $plugin_name, $version ) {
    $this->plugin_name = $plugin_name;
    $this->version = $version;
  }

  public function getSalesSparkline(){
    $this->load_wc_dependencies();
    $args   = Xophz_Compass::get_input_json();

    // $reports = new WC_Admin_Reports();
    // $salesByDate = $reports->get_report('sales_by_date');

    $salesByDate = new WC_Report_Sales_By_Date();

    Xophz_Compass::output_json([
      'sparkline'        => [
        // 'value' => $salesByDate->sales_sparkline(),
        'labels' => $salesByDate->get_chart_legend(),
      ] 
    ]);
  }

  /** Money values from SQL as floats rounded to cents (intval dropped them: $0.99 read as $0). */
  public static function money_series( array $values ): array {
    return array_map( static fn( $v ) => round( (float) $v, 2 ), $values );
  }

  public function getTotalOrders(){
    global $wpdb;

    $hpos_enabled = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    if ( $hpos_enabled ) {
      $results = $wpdb->get_results("
        SELECT 
          MONTHNAME(o.date_created_gmt) as month, 
          SUM(m.meta_value) AS total_shipping, 
          COUNT(DISTINCT o.id) AS total_orders
        FROM 
          {$wpdb->prefix}wc_orders o
        LEFT JOIN
          {$wpdb->prefix}wc_orders_meta m
          ON o.id = m.order_id AND m.meta_key = '_order_shipping'
        WHERE 
          o.date_created_gmt > DATE_SUB(now(), INTERVAL 6 MONTH)
        GROUP BY 
          YEAR(o.date_created_gmt), MONTH(o.date_created_gmt)
        ORDER BY YEAR(o.date_created_gmt) ASC, MONTH(o.date_created_gmt) ASC
      ");
    } else {
      $results = $wpdb->get_results("
        SELECT 
          MONTHNAME(posts.post_date) as month, 
          SUM(meta.meta_value) AS total_shipping, 
          COUNT(DISTINCT posts.ID) AS total_orders
        FROM 
          {$wpdb->posts} AS posts
        LEFT JOIN 
          {$wpdb->postmeta} AS meta 
          ON 
            posts.ID = meta.post_id AND meta.meta_key = '_order_shipping'
        WHERE 
          posts.post_type = 'shop_order'
          AND 
          posts.post_date > DATE_SUB(now(), INTERVAL 6 MONTH)
        GROUP BY 
          YEAR(posts.post_date), MONTH(posts.post_date)
        ORDER BY YEAR(posts.post_date) ASC, MONTH(posts.post_date) ASC
      ");
    }

    $labels = array_column($results,'month');
    $orders = array_map('intval', array_column($results,'total_orders'));
    $shipping = self::money_series( array_column( $results, 'total_shipping' ) );

    $total_orders = array_sum($orders);
    $total_shipping = round( array_sum( $shipping ), 2 );

    Xophz_Compass::output_json([
      'sparkline' =>  [
        'labels' => $labels,
        'value' => $orders
      ],
      'total_orders'        => $total_orders,
      'total_shipping'      => $total_shipping,
    ]);
  }
  public function getTotalUsers(){
    global $wpdb;
    $results = $wpdb->get_results("
      SELECT 
        MONTHNAME(FROM_UNIXTIME(meta.meta_value)) as month, 
        COUNT(users.ID) AS total_users
      FROM 
        {$wpdb->users} AS users 
      LEFT JOIN 
        {$wpdb->usermeta} AS meta 
        ON 
          users.ID = meta.user_id
      WHERE 
        meta.meta_key = 'wc_last_active'
        AND 
        meta.meta_value > UNIX_TIMESTAMP(now() - INTERVAL 6 MONTH)
      GROUP BY 
        YEAR(FROM_UNIXTIME(meta.meta_value)), MONTH(FROM_UNIXTIME(meta.meta_value))
      ORDER BY YEAR(FROM_UNIXTIME(meta.meta_value)) ASC, MONTH(FROM_UNIXTIME(meta.meta_value)) ASC
    ");

    $labels = array_column($results,'month');
    $users = array_map('intval', array_column($results,'total_users'));

    $total_users = array_sum($users);

    Xophz_Compass::output_json([
      'sparkline' =>  [
        'labels' => $labels,
        'value' => $users
      ],
      'total_users'        => $total_users,
    ]);
  }

  public function getTotalViews(){
    global $wpdb;
    $results = $wpdb->get_results("
      SELECT 
        MONTHNAME(post_date) as month, 
        SUM(CAST(meta.meta_value AS UNSIGNED)) AS total_views, 
        COUNT(DISTINCT posts.ID) AS total_posts 
      FROM 
        {$wpdb->posts} AS posts
      LEFT JOIN 
        {$wpdb->postmeta} AS meta 
        ON 
          posts.ID = meta.post_id
      WHERE 
        meta.meta_key IN ('post_views_count', '_views_count', 'views', '_post_views_count', 'post_views')
        AND 
        post_date > DATE_SUB(now(), INTERVAL 6 MONTH)
        AND 
        posts.post_status = 'publish'
      GROUP BY 
        YEAR(posts.post_date), MONTH(posts.post_date)
      ORDER BY YEAR(posts.post_date) ASC, MONTH(posts.post_date) ASC
    ");

    $labels = array_column($results,'month');
    $views = array_map('intval', array_column($results,'total_views'));
    $posts = array_map('intval', array_column($results,'total_posts'));

    $total_views = array_sum($views);
    $total_posts = array_sum($posts);

    // If no post_views_count meta keys exist yet, fallback to published post count
    if ($total_views === 0) {
      $fallback_results = $wpdb->get_results("
        SELECT 
          MONTHNAME(post_date) as month, 
          COUNT(ID) AS total_posts 
        FROM 
          {$wpdb->posts}
        WHERE 
          post_type IN ('post', 'product', 'page')
          AND 
          post_status = 'publish'
          AND 
          post_date > DATE_SUB(now(), INTERVAL 6 MONTH)
        GROUP BY 
          YEAR(post_date), MONTH(post_date)
        ORDER BY YEAR(post_date) ASC, MONTH(post_date) ASC
      ");

      if (!empty($fallback_results)) {
        $labels = array_column($fallback_results, 'month');
        $posts = array_map('intval', array_column($fallback_results, 'total_posts'));
        $total_posts = array_sum($posts);
        $views = $posts;
        $total_views = $total_posts;
      }
    }

    Xophz_Compass::output_json([
      'sparkline' =>  [
        'labels' => $labels,
        'value' => $views
      ],
      'total_views'        => $total_views,
      'total_posts'        => $total_posts,
    ]);
  }

  public function getTotalSales() {
    global $wpdb;
    
    $hpos_enabled = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

    if ( $hpos_enabled ) {
      $results = apply_filters( 'woocommerce_reports_sales_overview_order_totals', $wpdb->get_results("
        SELECT 
          MONTHNAME(date_created_gmt) as month, 
          SUM(total_amount) AS total_sales, 
          COUNT(id) AS total_orders 
        FROM 
          {$wpdb->prefix}wc_orders
        WHERE 
          status IN ( '" 
            . implode( "','", array( 'wc-completed', 'wc-processing', 'wc-refunded' ) ) . "' 
          )
          AND 
          date_created_gmt > DATE_SUB(now(), INTERVAL 6 MONTH)
        GROUP BY 
          YEAR(date_created_gmt), MONTH(date_created_gmt)
        ORDER BY YEAR(date_created_gmt) ASC, MONTH(date_created_gmt) ASC
      "));
    } else {
      $results = apply_filters( 'woocommerce_reports_sales_overview_order_totals', $wpdb->get_results("
        SELECT 
          MONTHNAME(posts.post_date) as month, 
          SUM(meta.meta_value) AS total_sales, 
          COUNT(DISTINCT posts.ID) AS total_orders 
        FROM 
          {$wpdb->posts} AS posts
        LEFT JOIN 
          {$wpdb->postmeta} AS meta 
        ON 
          posts.ID = meta.post_id AND meta.meta_key = '_order_total'
        WHERE 
          posts.post_type = 'shop_order'
          AND 
          posts.post_status IN ( '" 
            . implode( "','", array( 'wc-completed', 'wc-processing', 'wc-refunded' ) ) . "' 
          )
          AND 
          posts.post_date > DATE_SUB(now(), INTERVAL 6 MONTH)
        GROUP BY 
          YEAR(posts.post_date), MONTH(posts.post_date)
        ORDER BY YEAR(posts.post_date) ASC, MONTH(posts.post_date) ASC
      "));
    }

    $years = array_column($results,'month');
    $totals = self::money_series( array_column( $results, 'total_sales' ) );

    $total_sales = round( array_sum( $totals ), 2 );

    Xophz_Compass::output_json([
      'sparkline' =>  [
        'labels' => $years,
        'value' => $totals
      ],
      'total_sales'        => $total_sales
    ]);
  }

  public function getReport(){
    $this->load_wc_dependencies();
    $reports = new WC_Admin_Reports();
    $args   = Xophz_Compass::get_input_json();
    Xophz_Compass::output_json([
      'report'        => $reports->get_report($args->report)
    ]);
  }
  
  public function getReports(){
    $this->load_wc_dependencies();
    if (!class_exists('WC_Admin_Reports')) {
       Xophz_Compass::output_json(['reports' => []]);
       return;
    }
    $reports = new WC_Admin_Reports();
    Xophz_Compass::output_json([
      'reports'        => $reports->get_reports()
    ]);
  }
}
