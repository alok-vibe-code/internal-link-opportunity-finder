<?php
namespace Alok\LinkFinder;

final class Store {
	public const LIMIT = 3000;
	private $db;
	private $scopes;
	private $documents;
	private $runs;

	public function __construct($db) {
		$this->db = $db;
		$this->scopes = $db->prefix . 'alok_ilf_scopes';
		$this->documents = $db->prefix . 'alok_ilf_documents';
		$this->runs = $db->prefix . 'alok_ilf_runs';
	}

	public function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $this->db->get_charset_collate();
		dbDelta("CREATE TABLE $this->scopes (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			scope_key char(64) NOT NULL,
			url text NOT NULL,
			status varchar(12) NOT NULL,
			created bigint unsigned NOT NULL,
			touched bigint unsigned NOT NULL,
			expires bigint unsigned NOT NULL,
			state longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY scope_expiry (scope_key,expires),
			KEY status_touched (status,touched)
		) $charset;
		CREATE TABLE $this->documents (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			scope_id bigint unsigned NOT NULL,
			url_key char(64) NOT NULL,
			url text NOT NULL,
			status varchar(12) NOT NULL,
			payload longblob NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY scope_url (scope_id,url_key),
			KEY scope_status (scope_id,status,id)
		) $charset;
		CREATE TABLE $this->runs (
			id bigint unsigned NOT NULL AUTO_INCREMENT,
			run_key char(48) NOT NULL,
			scope_id bigint unsigned NOT NULL,
			visitor char(64) NOT NULL,
			status varchar(12) NOT NULL,
			created bigint unsigned NOT NULL,
			touched bigint unsigned NOT NULL,
			target text NOT NULL,
			anchor varchar(160) NOT NULL,
			state longtext NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY run_key (run_key),
			KEY visitor_created (visitor,created),
			KEY status_touched (status,touched),
			KEY created (created)
		) $charset;");
	}

	public function lock($purpose) {
		$key = $this->lock_key($purpose);
		return (string) $this->db->get_var($this->db->prepare('SELECT GET_LOCK(%s, 0)', $key)) === '1';
	}

	public function unlock($purpose) {
		$this->db->get_var($this->db->prepare('SELECT RELEASE_LOCK(%s)', $this->lock_key($purpose)));
	}

	private function lock_key($purpose) {
		return 'alok_ilf_' . substr(hash('sha256', DB_NAME . $this->db->prefix), 0, 32) . '_' . $purpose;
	}

	public function create_run($url, $target, $anchor, $visitor) {
		$now = time();
		$recent = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM $this->runs WHERE visitor = %s AND created >= %d", $visitor, $now - HOUR_IN_SECONDS));
		$daily = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM $this->runs WHERE created >= %d", $now - DAY_IN_SECONDS));
		if ((int) $recent >= 8 || (int) $daily >= 120) {
			return new \WP_Error('finder_limit', 'The scan limit has been reached. Please try again later.', array('status' => 429));
		}
		$key = hash('sha256', 'article-v2|' . Public_Web::identity($url));
		$scope = $this->db->get_row($this->db->prepare("SELECT * FROM $this->scopes WHERE scope_key = %s AND expires > %d ORDER BY id DESC LIMIT 1", $key, $now));
		$reused = (bool) $scope;
		if (!$scope) {
			$active = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM $this->scopes WHERE status = 'active' AND expires > %d", $now));
			$recent_scopes = $this->db->get_var($this->db->prepare("SELECT COUNT(*) FROM $this->scopes WHERE created > %d", $now - DAY_IN_SECONDS));
			if ((int) $active >= 4 || (int) $recent_scopes >= 12) {
				return new \WP_Error('finder_busy', 'The scan queue is full. Please try again later.', array('status' => 429));
			}
			$inserted = $this->db->insert($this->scopes, array(
				'scope_key' => $key,
				'url' => $url,
				'status' => 'active',
				'created' => $now,
				'touched' => 0,
				'expires' => $now + DAY_IN_SECONDS,
				'state' => '{}',
			));
			if (!$inserted) {
				return $this->write_error();
			}
			$scope_id = $this->db->insert_id;
		} else {
			$scope_id = $scope->id;
		}
		$token = bin2hex(random_bytes(24));
		$result = $this->db->insert($this->runs, array(
			'run_key' => $token,
			'scope_id' => $scope_id,
			'visitor' => $visitor,
			'status' => 'active',
			'created' => $now,
			'touched' => 0,
			'target' => $target,
			'anchor' => $anchor,
			'state' => wp_json_encode(array('reused' => $reused)),
		));
		return $result ? array('id' => $token) : $this->write_error();
	}

	private function write_error() {
		return new \WP_Error('finder_storage', 'The scan could not be saved. Please try again later.', array('status' => 503));
	}

	public function report($key) {
		$run = $this->db->get_row($this->db->prepare("SELECT * FROM $this->runs WHERE run_key = %s AND created > %d", $key, time() - DAY_IN_SECONDS));
		if (!$run) {
			return null;
		}
		$scope = $this->scope($run->scope_id);
		$state = json_decode($run->state, true) ?: array();
		$scan = $scope ? (json_decode($scope->state, true) ?: array()) : array();
		$counts = $scope ? $this->counts($scope->id) : array();
		return array(
			'status' => !$scope || $scope->expires < time() ? 'expired' : $run->status,
			'phase' => !$scope ? 'expired' : (!$scope->touched ? 'queued' : ($scope->status === 'done' ? 'ranking' : 'scanning')),
			'reused' => !empty($state['reused']),
			'limited' => !empty($scan['limited']),
			'paused' => ($scan['retry_at'] ?? 0) > time(),
			'discovery_incomplete' => !empty($scan['discovery_incomplete']),
			'target_unavailable' => !empty($state['target_unavailable']),
			'coverage' => array(
				'discovered' => array_sum($counts),
				'scanned' => $counts['scanned'] ?? 0,
				'skipped' => $counts['skipped'] ?? 0,
				'unavailable' => $counts['unavailable'] ?? 0,
			),
			'matching' => $state['matching'] ?? 0,
			'linked_total' => $state['linked_total'] ?? 0,
			'opportunities' => array_values($state['opportunities'] ?? array()),
			'already_linked' => array_values($state['already_linked'] ?? array()),
		);
	}

	private function counts($id) {
		$rows = $this->db->get_results($this->db->prepare("SELECT status, COUNT(*) AS amount FROM $this->documents WHERE scope_id = %d GROUP BY status", $id), ARRAY_A);
		return array_map('intval', array_column($rows ?: array(), 'amount', 'status'));
	}

	public function active_scope() {
		return $this->db->get_row($this->db->prepare("SELECT * FROM $this->scopes WHERE status = 'active' AND expires > %d ORDER BY touched,id LIMIT 1", time()));
	}

	public function scope($id) {
		return $this->db->get_row($this->db->prepare("SELECT * FROM $this->scopes WHERE id = %d", $id));
	}

	public function save_scope($id, $state, $done) {
		$now = time();
		$changes = array('state' => wp_json_encode($state), 'touched' => $now);
		if ($done) {
			$changes['status'] = 'done';
			$changes['expires'] = $now + 7 * DAY_IN_SECONDS;
		}
		$this->db->update($this->scopes, $changes, array('id' => $id));
	}

	public function add_documents($scope_id, $candidates) {
		$remaining = self::LIMIT - array_sum($this->counts($scope_id));
		$limited = $remaining <= 0;
		foreach (array_chunk($candidates, 100, true) as $chunk) {
			if ($remaining <= 0) {
				return true;
			}
			$values = array();
			foreach (array_slice($chunk, 0, $remaining, true) as $identity => $url) {
				$values[] = $this->db->prepare('(%d, %s, %s, %s)', $scope_id, hash('sha256', $identity), $url, 'pending');
			}
			$added = $this->db->query("INSERT IGNORE INTO $this->documents (scope_id,url_key,url,status) VALUES " . implode(',', $values));
			$remaining -= (int) $added;
			if (count($chunk) > count($values)) {
				// Try the rest of this chunk when earlier entries were duplicates.
				$limited = $this->add_documents($scope_id, array_slice($chunk, count($values), null, true)) || $limited;
				$remaining = self::LIMIT - array_sum($this->counts($scope_id));
			}
		}
		return $limited || $remaining === 0;
	}

	public function pending_document($id) {
		return $this->db->get_row($this->db->prepare("SELECT id,url FROM $this->documents WHERE scope_id = %d AND status = 'pending' ORDER BY id LIMIT 1", $id));
	}

	public function save_document($id, $status, $article) {
		$data = $article ? gzencode(wp_json_encode($article, JSON_INVALID_UTF8_SUBSTITUTE), 5) : null;
		$this->db->update($this->documents, array('status' => $status, 'payload' => $data), array('id' => $id));
	}

	public function processed_documents($scope_id, $cursor) {
		return $this->db->get_results($this->db->prepare("SELECT id,status,payload FROM $this->documents WHERE scope_id = %d AND id > %d AND status <> 'pending' ORDER BY id LIMIT 75", $scope_id, $cursor));
	}

	public function active_runs() {
		return $this->db->get_results($this->db->prepare("SELECT * FROM $this->runs WHERE status = 'active' AND created > %d ORDER BY touched,id LIMIT 10", time() - DAY_IN_SECONDS));
	}

	public function save_run($id, $state, $status) {
		$this->db->update($this->runs, array(
			'state' => wp_json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE),
			'status' => $status,
			'touched' => time(),
		), array('id' => $id));
	}

	public function cleanup() {
		$now = time();
		$this->db->query($this->db->prepare("DELETE FROM $this->runs WHERE created <= %d LIMIT 120", $now - DAY_IN_SECONDS));
		$expired = $this->db->get_col($this->db->prepare("SELECT id FROM $this->scopes WHERE expires <= %d ORDER BY expires LIMIT 2", $now));
		foreach ($expired as $id) {
			$this->db->delete($this->documents, array('scope_id' => $id));
			$this->db->delete($this->scopes, array('id' => $id));
		}
	}
}
