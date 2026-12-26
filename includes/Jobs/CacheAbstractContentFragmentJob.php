<?php

/**
 * @file
 * @ingroup Extensions
 * @copyright 2020– Abstract Wikipedia team; see AUTHORS.txt
 * @license MIT
 */

namespace MediaWiki\Extension\WikiLambda\Jobs;

use MediaWiki\Extension\WikiLambda\AbstractContent\AbstractWikiCaller;
use MediaWiki\Extension\WikiLambda\AbstractContent\AbstractWikiRequest;
use MediaWiki\Extension\WikiLambda\HttpStatus;
use MediaWiki\Extension\WikiLambda\WikiLambdaServices;
use MediaWiki\JobQueue\GenericParameterJob;
use MediaWiki\JobQueue\Job;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use Psr\Log\LoggerInterface;
use Wikimedia\ObjectCache\BagOStuff;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat as TS;

/**
 * Asynchronous job run on Abstract Wiki to refresh an Abstract Content
 * fragment which is only available in the cache in an older version.
 * This job requests Wikifunctions to re-render the fragment via the
 * wikilambda_function_call Action API and updates the cached value
 *
 * Queued by:
 * * AWFragmentStore::getLatestRenderedAWFragment when fresh fragment
 *   is missing. This can be called from:
 *   * ActionApi/ApiAbstractWikiRunFragment
 *   * maintenance/updateAbstractWikiArticleStore
 */
class CacheAbstractContentFragmentJob extends Job implements GenericParameterJob {
	private const MAX_RETRIES = 3;
	private const RETRY_DELAY = 60;
	// Beyond a day, leave recovery to a later page-driven request instead of queueing a job indefinitely.
	private const MAX_RETRY_DELAY = BagOStuff::TTL_DAY;
	private const RETRY_GRACE = BagOStuff::TTL_HOUR;

	private LoggerInterface $logger;
	private AbstractWikiRequest $abstractWikiRequest;

	/**
	 * @inheritDoc
	 */
	public function __construct( array $params ) {
		parent::__construct( 'cacheAbstractContentFragment', $params );

		// Non-injected items
		$this->logger = LoggerFactory::getInstance( 'WikiLambdaAbstract' );

		$this->abstractWikiRequest = WikiLambdaServices::getAbstractWikiRequest();

		// TODO (T434284) Remove date from the log once the old jobs have been drained
		$this->logger->info(
			__CLASS__ . ' created',
			[
				'qid' => $params['qid'],
				'language' => $params['language'],
				'date' => $params['date'] ?? null,
				'datetime' => $params['datetime'] ?? null,
				'fragmentKey' => $params['fragmentKey']
			]
		);
	}

	/**
	 * Asynchronous job to re-generate and rfresh the rendered fragment in the cache.
	 * * Makes a remote call to Wikifunctions wikilambda_function_call to evaluate a fragment fragment
	 * * Sanitizes the HTML response.
	 * * Caches resulting fragment under fresh and stale cache keys.
	 *
	 * @return bool
	 */
	public function run() {
		$services = MediaWikiServices::getInstance();
		$stash = $services->getMainObjectStash();
		$key = self::makeRetryKey(
			$stash, $this->params['qid'], $this->params['language'], $this->params['fragmentKey']
		);
		$retryToken = $this->params['retryToken'] ?? null;

		// The queue deduplicates pending jobs, not necessarily in-flight renders.
		// Keep the local-cluster mutex separate from MainStash's own SQL write locks.
		$mutexCache = $services->getObjectCacheFactory()->getLocalClusterInstance();
		$lockKey = $mutexCache->makeGlobalKey(
			'WikiLambdaAbstractFragmentRetryLock', $this->params['qid'],
			$this->params['language'], $this->params['fragmentKey']
		);
		$lock = $mutexCache->getScopedLock( $lockKey, 0, BagOStuff::TTL_MINUTE * 5 );
		if ( !$lock ) {
			return true;
		}

		$state = $stash->get( $key, BagOStuff::READ_LATEST );
		$now = (int)ConvertibleTimestamp::time();
		if ( $retryToken !== null ) {
			// Only the currently scheduled retry may render, and only once its delay has elapsed.
			if (
				!is_array( $state ) || $state['retryToken'] !== $retryToken ||
				$state['notBefore'] > $now
			) {
				return true;
			}
		} elseif ( self::hasPendingRetry( $state, $now ) ) {
			return true;
		}

		return $this->renderFragment( $stash, $key, $services, is_array( $state ) );
	}

	private function renderFragment(
		BagOStuff $stash, string $key, MediaWikiServices $services, bool $hasRetryState
	): bool {
		$fragment = $this->params['fragment'];
		$qid = $this->params['qid'];
		$language = $this->params['language'];
		$fragmentKey = $this->params['fragmentKey'];

		// TODO (T434284) Transitional code: we should remove this when the
		// old job queue drains, and we are ready to use datetime directly:
		if ( isset( $this->params['datetime'] ) ) {
			$datetime = $this->params['datetime'];
		} else {
			// Transform date 'Y-m-d' into compatible datetime if the
			// job queue has any lingering job with the old parameters
			$datetime = ( new ConvertibleTimestamp( $this->params['date'] . ' 00:00:00' ) )
				->getTimestamp( TS::MW );
		}

		$this->logger->info(
			__CLASS__ . ' initiated for qid:{qid} language:{language} and datetime:{datetime} ',
			[
				'qid' => $qid,
				'language' => $language,
				'datetime' => $datetime,
				'fragmentKey' => $fragmentKey
			]
		);

		$cachedValue = $this->abstractWikiRequest->fetchRenderedAWFragment(
			$fragment,
			$qid,
			$language,
			$datetime,
			$fragmentKey,
			/* freshResult= */ false,
			// None for a logged-out caller, or in a job queued before T449037
			isset( $this->params['caller'] ) ? AbstractWikiCaller::newFromArray( $this->params['caller'] ) : null,
			/* includeRetryAfter= */ true
		);

		$httpStatusCode = $cachedValue['success'] ? HttpStatus::OK : (int)$cachedValue['value']['httpStatusCode'];

		// Find out if the failure was due to rendering service unavailable, and retry only in that case
		if ( $cachedValue[ 'success' ] === false ) {
			if (
				$httpStatusCode === HttpStatus::TOO_MANY_REQUESTS ||
				$httpStatusCode === HttpStatus::SERVICE_UNAVAILABLE
			) {
				// AbstractWikiRequest already logged the failure at the correct level.
				$this->logger->debug( __CLASS__
					. ' rate limited ({httpStatusCode}) for qid:{qid} language:{language} and datetime:{datetime} ',
					[
						'qid' => $qid,
						'language' => $language,
						'datetime' => $datetime,
						'fragmentKey' => $fragmentKey,
						'httpStatusCode' => $httpStatusCode
					]
				);
				$this->scheduleRetry( $stash, $key, $services, $cachedValue['retryAfter'] ?? null );
				return true;
			}
		}

		// A success or permanent content error ends the retry chain.
		if ( $hasRetryState ) {
			$stash->delete( $key );
		}

		$this->logger->info( __CLASS__
			. ' refresh fragment status:{httpStatusCode} for qid:{qid} language:{language} and datetime:{datetime} ',
			[
				'qid' => $qid,
				'language' => $language,
				'datetime' => $datetime,
				'fragmentKey' => $fragmentKey,
				'httpStatusCode' => $httpStatusCode
			]
		);
		// Return true to avoid retries
		return true;
	}

	/**
	 * Share retry state independently of the rendered fragment (which may contain a valid stale result).
	 */
	private static function makeRetryKey(
		BagOStuff $stash, string $qid, string $language, string $fragmentKey
	): string {
		return $stash->makeGlobalKey( 'WikiLambdaAbstractFragmentRetry', 'v1', $qid, $language, $fragmentKey );
	}

	/**
	 * @param mixed $state Cached retry state, or false when absent
	 * @param int $now Current UNIX time
	 * @return bool Whether an ordinary revalidation should wait
	 */
	private static function hasPendingRetry( $state, int $now ): bool {
		return is_array( $state ) && ( $state['retryToken'] !== null || $state['notBefore'] > $now );
	}

	/**
	 * Used by the fragment store to avoid queueing a new job during a retry chain.
	 */
	public static function isInRetryCooldown(
		BagOStuff $stash, string $qid, string $language, string $fragmentKey
	): bool {
		$key = self::makeRetryKey( $stash, $qid, $language, $fragmentKey );
		return self::hasPendingRetry( $stash->get( $key ), (int)ConvertibleTimestamp::time() );
	}

	private function scheduleRetry(
		BagOStuff $stash, string $key, MediaWikiServices $services, ?string $retryAfter
	): void {
		$retryCount = $this->params['retryCount'] ?? 0;
		$now = (int)ConvertibleTimestamp::time();
		$delay = $this->getRetryDelay( $retryCount, $retryAfter, $now );
		$notBefore = $now + ( $delay ?? self::MAX_RETRY_DELAY );
		$jobQueueGroup = $services->getJobQueueGroup();
		$retryToken = null;
		if (
			$delay !== null && $retryCount < self::MAX_RETRIES &&
			$jobQueueGroup->get( 'cacheAbstractContentFragment' )->delayedJobsEnabled()
		) {
			$retryToken = bin2hex( random_bytes( 16 ) );
		}

		// Store the cooldown before publishing the job. A bounded grace period covers queue lag.
		// If enqueueing fails, later page views can recover after this state expires.
		$state = [ 'notBefore' => $notBefore, 'retryToken' => $retryToken ];
		$ttl = ( $notBefore - $now ) + ( $retryToken !== null ? self::RETRY_GRACE : 0 );
		if ( !$stash->set( $key, $state, $ttl ) ) {
			$this->logger->warning( __CLASS__ . ' could not persist fragment retry state' );
			return;
		}

		if ( $retryToken !== null ) {
			$retryParams = $this->params;
			$retryParams['retryCount'] = $retryCount + 1;
			$retryParams['retryToken'] = $retryToken;
			$retryParams['jobReleaseTimestamp'] = wfTimestamp( TS::MW, $notBefore );
			$jobQueueGroup->push( new self( $retryParams ) );
		}
	}

	/**
	 * Retry-After is a lower bound, not a replacement for positive exponential backoff.
	 * A valid but excessively long delay suppresses automatic retries.
	 */
	private function getRetryDelay( int $retryCount, ?string $retryAfter, int $now ): ?int {
		$backoff = self::RETRY_DELAY * ( 2 ** min( $retryCount, self::MAX_RETRIES ) );
		$delay = mt_rand( $backoff, $backoff * 2 );
		if ( $retryAfter === null ) {
			return $delay;
		}

		$retryAfter = trim( $retryAfter );
		if ( ctype_digit( $retryAfter ) ) {
			// Compare before casting to avoid overflow on an oversized header.
			if ( (float)$retryAfter > self::MAX_RETRY_DELAY ) {
				return null;
			}
			return max( $delay, (int)$retryAfter );
		}

		// HTTP-date permits IMF-fixdate and two obsolete formats; reject relative dates.
		if ( preg_match(
			'/^(?:[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT|'
			. '[A-Za-z]+, \d{2}-[A-Za-z]{3}-\d{2} \d{2}:\d{2}:\d{2} GMT|'
			. '[A-Za-z]{3} [A-Za-z]{3} [ \d]\d \d{2}:\d{2}:\d{2} \d{4})$/D',
			$retryAfter
		) ) {
			// The obsolete asctime format omits the timezone but is defined in GMT.
			$date = str_ends_with( $retryAfter, ' GMT' ) ? $retryAfter : $retryAfter . ' GMT';
			$timestamp = strtotime( $date, $now );
			if ( $timestamp !== false ) {
				$serverDelay = $timestamp - $now;
				return $serverDelay > self::MAX_RETRY_DELAY ? null : max( $delay, $serverDelay );
			}
		}
		return $delay;
	}

	/**
	 * @inheritDoc
	 */
	public function ignoreDuplicates() {
		// We've carefully chosen the parameters so this Job is shared across multiple uses, so don't run it
		// in parallel and have MediaWiki de-duplicate requests.
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function getDeduplicationInfo() {
		$info = parent::getDeduplicationInfo();
		// Ordinary jobs are deduplicated by fragment identity, not by render date or caller.
		$info[ 'params' ] = [
			'qid' => $this->params['qid'],
			'language' => $this->params['language'],
			'fragment' => $this->params['fragment']
		];
		// A normal job already in the queue must not discard the delayed retry.
		if ( isset( $this->params['retryToken'] ) ) {
			$info['params']['retryToken'] = $this->params['retryToken'];
		}

		return $info;
	}

	/**
	 * @inheritDoc
	 */
	public function allowRetries() {
		return true;
	}
}
