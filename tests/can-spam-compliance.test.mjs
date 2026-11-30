import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const pluginRoot = path.resolve(__dirname, '..');
const handlerPath = path.join(pluginRoot, 'includes', 'class-bomb-bag-email-handler.php');
const restPath = path.join(pluginRoot, 'includes', 'class-bomb-bag-rest.php');

function runPhp(phpBody) {
  const bootstrap = `
    $GLOBALS['mock_options'] = array();
    $GLOBALS['mock_wpdb_updates'] = array();
    class WP_Error {
      public $code;
      public $message;
      public $data;
      public function __construct($code, $message = '', $data = array()) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
      }
    }
    class WP_REST_Response {
      public $data;
      public $status;
      public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = $status;
      }
    }
    class WP_REST_Request {
      private $method;
      private $params;
      public function __construct($method = 'GET', $params = array()) {
        $this->method = $method;
        $this->params = $params;
      }
      public function get_method() { return $this->method; }
      public function get_param($key) { return $this->params[$key] ?? null; }
      public function get_json_params() { return $this->params; }
    }
    function get_option($key, $default = false) {
      return array_key_exists($key, $GLOBALS['mock_options']) ? $GLOBALS['mock_options'][$key] : $default;
    }
    function update_option($key, $val) {
      $GLOBALS['mock_options'][$key] = $val;
      return true;
    }
    function sanitize_text_field($str) { return trim(strip_tags((string) $str)); }
    function esc_html($str) { return htmlspecialchars((string) $str, ENT_QUOTES, 'UTF-8'); }
    function esc_url($url) { return (string) $url; }
    function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim($path, '/'); }
    function add_query_arg($args, $url) {
      $sep = strpos($url, '?') === false ? '?' : '&';
      return $url . $sep . http_build_query($args);
    }
    function current_time($type) { return '2026-11-29 00:00:00'; }
    function wp_json_encode($val) { return json_encode($val); }
    function rest_ensure_response($val) { return new WP_REST_Response($val, 200); }
    class Mock_WPDB {
      public $prefix = 'wp_';
      public $last_error = '';
      public function prepare($query, ...$args) { return $query; }
      public function get_row($query) {
        if (strpos($query, 'bomb_bag_campaigns') !== false) {
          return (object) array('id' => 1, 'status' => 'draft', 'list_id' => 2);
        }
        if (strpos($query, 'bomb_bag_emails') !== false) {
          return (object) array('id' => 9, 'campaign_id' => 1, 'subscriber_id' => 42, 'tracking_id' => 'tok_abc');
        }
        return null;
      }
      public function get_var($query) { return 0; }
      public function get_results($query) { return array(); }
      public function update($table, $data, $where) {
        $GLOBALS['mock_wpdb_updates'][] = array('table' => $table, 'data' => $data, 'where' => $where);
        return 1;
      }
      public function insert($table, $data) { return 1; }
    }
    $wpdb = new Mock_WPDB();
    require_once ${JSON.stringify(handlerPath)};
    require_once ${JSON.stringify(restPath)};
  `;
  const stdout = execFileSync('php', ['-r', bootstrap + '\n' + phpBody], { encoding: 'utf8' });
  return JSON.parse(stdout);
}

test('queue_campaign blocks commercial sends when physical_address is blank', () => {
  const result = runPhp(`
    $handler = new Xophz_Compass_Bomb_Bag_Email_Handler();
    $res = $handler->queue_campaign(1);
    echo json_encode(array(
      'is_error' => $res instanceof WP_Error,
      'code' => $res instanceof WP_Error ? $res->code : null,
      'status' => $res instanceof WP_Error ? ($res->data['status'] ?? null) : null,
    ));
  `);
  assert.equal(result.is_error, true);
  assert.equal(result.code, 'missing_physical_address');
  assert.equal(result.status, 422);
});

test('build_compliance_headers emits List-Unsubscribe and RFC 8058 List-Unsubscribe-Post', () => {
  const result = runPhp(`
    $handler = new Xophz_Compass_Bomb_Bag_Email_Handler();
    echo json_encode($handler->build_compliance_headers('Compass', 'mail@example.test', 'tok_123'));
  `);
  assert.ok(result.some((h) => h.startsWith('List-Unsubscribe: <https://example.test/wp-json/xophz-compass/v1/bomb-bag/track?px_track=unsubscribe&t_id=tok_123>')));
  assert.ok(result.includes('List-Unsubscribe-Post: List-Unsubscribe=One-Click'));
});

test('ensure_compliance_footer injects unsubscribe link and postal address before </body> once', () => {
  const result = runPhp(`
    $GLOBALS['mock_options']['bomb_bag_settings'] = array(
      'physical_address' => '100 Example Plaza, Suite 200, Example City, CO 80000',
    );
    $handler = new Xophz_Compass_Bomb_Bag_Email_Handler();
    $html = '<html><body><p>Hello world</p></body></html>';
    $first = $handler->ensure_compliance_footer($html, 'tok_xyz');
    $second = $handler->ensure_compliance_footer($first, 'tok_xyz');
    echo json_encode(array(
      'first' => $first,
      'idempotent' => $first === $second,
    ));
  `);
  assert.ok(result.first.includes('100 Example Plaza, Suite 200, Example City, CO 80000'));
  assert.ok(result.first.includes('px_track=unsubscribe'));
  assert.ok(result.first.indexOf('bomb-bag-compliance-footer') < result.first.indexOf('</body>'));
  assert.equal(result.idempotent, true);
});

test('POST /bomb-bag/track with px_track=unsubscribe returns HTTP 200 and unsubscribes subscriber', () => {
  const result = runPhp(`
    $rest = new Xophz_Compass_Bomb_Bag_REST();
    $req = new WP_REST_Request('POST', array(
      'px_track' => 'unsubscribe',
      't_id' => 'tok_abc',
      'List-Unsubscribe' => 'One-Click',
    ));
    $res = $rest->handle_tracking_request($req);
    echo json_encode(array(
      'status' => $res instanceof WP_REST_Response ? $res->status : null,
      'data' => $res instanceof WP_REST_Response ? $res->data : null,
      'updates' => $GLOBALS['mock_wpdb_updates'],
    ));
  `);
  assert.equal(result.status, 200);
  assert.deepEqual(result.data, { unsubscribed: true, one_click: true });
  assert.ok(
    result.updates.some((u) => u.table === 'wp_bomb_bag_subscribers' && u.data.status === 'unsubscribed' && u.where.id === 42)
  );
});

test('open-tracking pixel can be disabled via disable_open_tracking setting', () => {
  const result = runPhp(`
    $handler = new Xophz_Compass_Bomb_Bag_Email_Handler();
    $defaultOn = $handler->is_open_tracking_enabled();
    $GLOBALS['mock_options']['bomb_bag_settings'] = array('disable_open_tracking' => true);
    $disabled = $handler->is_open_tracking_enabled();
    echo json_encode(array('defaultOn' => $defaultOn, 'disabled' => $disabled));
  `);
  assert.equal(result.defaultOn, true);
  assert.equal(result.disabled, false);
});
