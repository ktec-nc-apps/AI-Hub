<?php
/** Two questions that arrive at the same moment are both counted, so the limit holds. */
declare(strict_types=1);
require __DIR__ . '/boot.php';

use OCA\AIHub\Service\LimitService;

$config = config(['getMaxParallelPerUser' => 2]);
$cf = cacheFactory();
$limits = build(LimitService::class, ['config' => $config, 'cacheFactory' => $cf]);
$cache = $cf->createDistributed('ai_hub');
// The second arrives between the first one's count and whatever the first does next.
$racing = new class($cache) implements OCP\IMemcache {
	public ?Closure $between = null;
	public function __construct(private OCP\IMemcache $in) {
	}
	public function inc($key, $step = 1) {
		$n = $this->in->inc($key, $step);
		if ($this->between !== null) {
			[$do, $this->between] = [$this->between, null];
			$do();
		}
		return $n;
	}
	public function get($key) { return $this->in->get($key); }
	public function set($key, $value, $ttl = 0) { return $this->in->set($key, $value, $ttl); }
	public function hasKey($key) { return $this->in->hasKey($key); }
	public function remove($key) { return $this->in->remove($key); }
	public function clear($prefix = '') { return $this->in->clear($prefix); }
	public function add($key, $value, $ttl = 0) { return $this->in->add($key, $value, $ttl); }
	public function dec($key, $step = 1) { return $this->in->dec($key, $step); }
	public function cas($key, $old, $new) { return $this->in->cas($key, $old, $new); }
	public function cad($key, $old) { return $this->in->cad($key, $old); }
	public function ncad(string $key, mixed $old): bool { return $this->in->ncad($key, $old); }
	public static function isAvailable(): bool { return true; }
};
$racing->between = static function () use ($limits) { $limits->take('alice'); };
$first = build(LimitService::class, ['config' => $config, 'cacheFactory' => stub(OCP\ICacheFactory::class, ['createDistributed' => static fn () => $racing])]);
$slots = $first->take('alice');
check('two at the same moment: both counted', $cache->get('run_user_alice') === 2, (string)$cache->get('run_user_alice'));
check('a third is over the limit of two', $limits->take('alice') === null);
$limits->release($slots);
$limits->release($slots);
$limits->release($slots); // one whose counter had already run out
check('the count never stays below zero', (int)$cache->get('run_user_alice') >= 0, json_encode($cache->get('run_user_alice')));
check('and two may ask again', $limits->take('alice') !== null && $limits->take('alice') !== null && $limits->take('alice') === null);
finish();
