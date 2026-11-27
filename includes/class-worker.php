<?php
namespace Alok\LinkFinder;

final class Worker {
	private $store;
	private $crawler;

	public function __construct(Store $store, Crawler $crawler) {
		$this->store = $store;
		$this->crawler = $crawler;
	}

	public function tick() {
		if (!$this->store->lock('worker')) {
			return;
		}
		try {
			$deadline = microtime(true) + 20;
			$this->store->cleanup();
			$scope = $this->store->active_scope();
			if ($scope) {
				$this->scan($scope, $deadline);
			}
			$target_read = false;
			foreach ($this->store->active_runs() as $run) {
				$state = json_decode($run->state, true) ?: array();
				if (!isset($state['criteria'])) {
					if ($target_read) {
						continue;
					}
					$target_read = true;
				}
				$next = $this->rank($run, $state);
				while ($next && microtime(true) < $deadline - 2) {
					$next = $this->rank($run, $next);
				}
				if (microtime(true) >= $deadline) {
					break;
				}
			}
		} finally {
			$this->store->unlock('worker');
		}
	}

	private function scan($scope, $deadline) {
		$state = json_decode($scope->state, true) ?: array();
		if (($state['retry_at'] ?? 0) > time()) {
			$this->store->save_scope($scope->id, $state, false);
			return;
		}
		unset($state['retry_at']);

		if (empty($state['limited']) && (!isset($state['visited']) || $state['maps'] || $state['listings'])) {
			$candidates = $this->crawler->discover($scope->url, $state);
			if ($candidates && $this->store->add_documents($scope->id, $candidates)) {
				$state['limited'] = true;
			}
		}
		// Save discovery separately so an interrupted article fetch can resume.
		$this->store->save_scope($scope->id, $state, false);

		for ($i = 0; $i < 12 && empty($state['retry_at']) && microtime(true) < $deadline - 5; ++$i) {
			$document = $this->store->pending_document($scope->id);
			if (!$document) {
				break;
			}
			list($status, $article) = $this->crawler->article($scope->url, $document->url, $state);
			$this->store->save_document($document->id, $status, $article);
			if (!empty($state['retry_at'])) {
				break;
			}
		}
		$frontier_done = !empty($state['limited']) || (!$state['maps'] && !$state['listings']);
		$this->store->save_scope($scope->id, $state, $frontier_done && !$this->store->pending_document($scope->id));
	}

	public function rank($run, $state) {
		$scope = $this->store->scope($run->scope_id);
		if (!$scope || $scope->expires <= time()) {
			$this->store->save_run($run->id, $state, 'expired');
			return;
		}
		if (!isset($state['criteria'])) {
			$scan = json_decode($scope->state, true) ?: array();
			if (($scan['retry_at'] ?? 0) > time() && Public_Web::host_key($scope->url) === Public_Web::host_key($run->target)) {
				return;
			}
			list($topic, $resolved) = $this->crawler->target($run->target, $scope->url, $scan);
			$state['criteria'] = Rank::criteria($run->anchor, $topic, $run->target, $resolved);
			$state['target_unavailable'] = $topic === '';
		}

		$documents = $this->store->processed_documents($scope->id, $state['cursor'] ?? 0);
		$opportunities = $state['opportunities'] ?? array();
		$linked = $state['already_linked'] ?? array();
		$seen = $state['seen'] ?? array();
		foreach ($documents as $document) {
			$state['cursor'] = (int) $document->id;
			if ($document->status !== 'scanned' || !$document->payload) {
				continue;
			}
			$article = json_decode(gzdecode($document->payload), true);
			if (!$article) {
				continue;
			}
			$result = Rank::article($article, $state['criteria']);
			if (!$result) {
				continue;
			}
			$key = substr(hash('sha256', Public_Web::identity($result['url'])), 0, 24);
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			if ($result['kind'] === 'already_linked') {
				$state['linked_total'] = ($state['linked_total'] ?? 0) + 1;
				if (count($linked) < 100) {
					$linked[] = $result;
				}
			} else {
				$state['matching'] = ($state['matching'] ?? 0) + 1;
				$opportunities[] = $result;
			}
		}
		usort($opportunities, static function ($a, $b) {
			return ($b['score'] <=> $a['score']) ?: strcmp($a['url'], $b['url']);
		});
		$state['seen'] = $seen;
		$state['opportunities'] = array_slice($opportunities, 0, 50);
		$state['already_linked'] = $linked;
		$finished = $scope->status === 'done' && count($documents) < 75;
		$this->store->save_run($run->id, $state, $finished ? 'done' : 'active');
		return count($documents) === 75 ? $state : null;
	}
}
