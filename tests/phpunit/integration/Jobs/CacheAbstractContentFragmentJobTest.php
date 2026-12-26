<?php

/**
 * WikiLambda integration test suite for the CacheAbstractContentFragmentJob class
 *
 * @copyright 2020– Abstract Wikipedia team; see AUTHORS.txt
 * @license MIT
 */

namespace MediaWiki\Extension\WikiLambda\Tests\Integration\Jobs;

use MediaWiki\Extension\WikiLambda\AbstractContent\AbstractWikiCaller;
use MediaWiki\Extension\WikiLambda\AbstractContent\AbstractWikiRequest;
use MediaWiki\Extension\WikiLambda\Jobs\CacheAbstractContentFragmentJob;
use MediaWiki\Extension\WikiLambda\Tests\Integration\WikiLambdaAbstractModeIntegrationTestCase;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobQueueMemory;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * @covers \MediaWiki\Extension\WikiLambda\Jobs\CacheAbstractContentFragmentJob
 * @group Database
 */
class CacheAbstractContentFragmentJobTest extends WikiLambdaAbstractModeIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->setService( 'MainObjectStash', new HashBagOStuff() );
		ConvertibleTimestamp::setFakeTime( 1800000000 );
	}

	protected function tearDown(): void {
		ConvertibleTimestamp::setFakeTime( false );
		parent::tearDown();
	}

	private function buildJob( array $overrides = [] ): CacheAbstractContentFragmentJob {
		return new CacheAbstractContentFragmentJob( array_merge( [
			'fragment' => [ 'Z1K1' => 'Z7', 'Z7K1' => 'Z801' ],
			'qid' => 'Q42',
			'language' => 'Z1002',
			'datetime' => '20260410405000',
			'fragmentKey' => 'some-fragment-key'
		], $overrides ) );
	}

	private function expectRetryIsQueued( int $retryCount, int $delay, bool $exactDelay = false ): void {
		$queue = new class( [
			'type' => 'cacheAbstractContentFragment',
			'domain' => 'testwiki',
			'idGenerator' => $this->getServiceContainer()->getGlobalIdGenerator()
		] ) extends JobQueueMemory {
			protected function supportsDelayedJobs() {
				return true;
			}
		};
		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->once() )
			->method( 'get' )
			->with( 'cacheAbstractContentFragment' )
			->willReturn( $queue );
		$jobQueueGroup->expects( $this->once() )
			->method( 'push' )
			->with( $this->callback( function ( $retryJob ) use ( $retryCount, $delay, $exactDelay ) {
				$this->assertSame( $retryCount, $retryJob->getParams()['retryCount'] );
				$releaseTimestamp = $retryJob->getReleaseTimestamp();
				$now = (int)ConvertibleTimestamp::time();
				if ( $exactDelay ) {
					$this->assertSame( $now + $delay, $releaseTimestamp );
				} else {
					$this->assertGreaterThanOrEqual( $now + $delay - 1, $releaseTimestamp );
					$this->assertLessThanOrEqual( $now + ( $delay * 2 ) + 1, $releaseTimestamp );
				}
				return true;
			} ) );
		$this->setService( 'JobQueueGroup', $jobQueueGroup );
	}

	public function testRun_success() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->with(
				[ 'Z1K1' => 'Z7', 'Z7K1' => 'Z801' ],
				'Q42',
				'Z1002',
				'20260410405000',
				'some-fragment-key'
			)
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );

		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		$this->assertTrue( $job->run() );
	}

	/**
	 * (T449037) The job charges the render to the caller who queued it.
	 */
	public function testRun_passesTheCaller() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->with(
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				$this->anything(),
				false,
				new AbstractWikiCaller( 'Reader', true )
			)
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob( [ 'caller' => [ 'name' => 'Reader', 'isNewbie' => true ] ] );

		$this->assertTrue( $job->run() );
	}

	// T434284 Make sure that any lingering jobs in the queue with the date
	// parameter can be properly executed with the new signature.
	public function testRun_success_dateParameter() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->with(
				[ 'Z1K1' => 'Z7', 'Z7K1' => 'Z801' ],
				'Q42',
				'Z1002',
				// method is called with full datetime built from
				// input date value and time set to 00:00:00
				'20260410000000',
				'some-fragment-key'
			)
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );

		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = new CacheAbstractContentFragmentJob( [
			'fragment' => [ 'Z1K1' => 'Z7', 'Z7K1' => 'Z801' ],
			'qid' => 'Q42',
			'language' => 'Z1002',
			'date' => '2026-04-10',
			'fragmentKey' => 'some-fragment-key'
		] );

		$this->assertTrue( $job->run() );
	}

	public function testRun_failedRender_badRequest() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'bad request',
					'httpStatusCode' => '400'
				]
			] );

		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		// Job returns true so that http 400 are not retried
		$this->assertTrue( $job->run() );
	}

	public function testRun_failedRender_serviceUnavailable() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'service unavailable',
					'httpStatusCode' => '503'
				]
			] );

		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		$this->expectRetryIsQueued( 1, 60 );
		$this->assertTrue( $job->run() );
	}

	public function testRun_failedRender_skipsRetryWhenQueueDoesNotSupportDelays() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'service unavailable',
					'httpStatusCode' => '503'
				]
			] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$queue = new JobQueueMemory( [
			'type' => 'cacheAbstractContentFragment',
			'domain' => 'testwiki',
			'idGenerator' => $this->getServiceContainer()->getGlobalIdGenerator()
		] );
		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->once() )
			->method( 'get' )
			->with( 'cacheAbstractContentFragment' )
			->willReturn( $queue );
		$jobQueueGroup->expects( $this->never() )->method( 'push' );
		$this->setService( 'JobQueueGroup', $jobQueueGroup );

		$job = $this->buildJob();

		$this->assertTrue( $job->run() );
	}

	public function testRun_failedRender_usesLongerDelayOnLaterRetry() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'service unavailable',
					'httpStatusCode' => '503'
				]
			] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob( [ 'retryCount' => 1 ] );

		$this->expectRetryIsQueued( 2, 120 );
		$this->assertTrue( $job->run() );
	}

	public function testRun_failedRender_honorsRetryAfter() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [ 'msg' => 'too many requests', 'httpStatusCode' => '429' ],
				'retryAfter' => '180'
			] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );
		$this->expectRetryIsQueued( 1, 180, true );
		$this->assertTrue( $this->buildJob()->run() );
	}

	public function testRun_failedRender_honorsRetryAfterDate() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->method( 'fetchRenderedAWFragment' )->willReturn( [
			'success' => false,
			'value' => [ 'msg' => 'too many requests', 'httpStatusCode' => '429' ],
			'retryAfter' => gmdate( 'D, d M Y H:i:s \G\M\T', (int)ConvertibleTimestamp::time() + 180 )
		] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );
		$this->expectRetryIsQueued( 1, 180, true );
		$this->assertTrue( $this->buildJob()->run() );
	}

	public function testRun_failedRender_stopsAfterRetryLimit() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'service unavailable',
					'httpStatusCode' => '503'
				]
			] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob( [ 'retryCount' => 3 ] );

		$this->assertTrue( $job->run() );
		$this->assertSame(
			0,
			$this->getServiceContainer()->getJobQueueGroup()->getQueueSizes()['cacheAbstractContentFragment'] ?? 0
		);
	}

	public function testRun_failedRender_tooManyRequests() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [
				'success' => false,
				'value' => [
					'msg' => 'too many requests',
					'httpStatusCode' => '429'
				]
			] );

		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		$this->expectRetryIsQueued( 1, 60 );
		$this->assertTrue( $job->run() );
	}

	/**
	 * @dataProvider provideUnusableRetryAfter
	 */
	public function testRun_failedRender_unusableRetryAfterUsesBackoff( string $header ) {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )->method( 'fetchRenderedAWFragment' )->willReturn( [
			'success' => false,
			'value' => [ 'httpStatusCode' => '429' ],
			'retryAfter' => $header
		] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );
		$this->expectRetryIsQueued( 1, 60 );
		$this->assertTrue( $this->buildJob()->run() );
	}

	public static function provideUnusableRetryAfter(): array {
		return [
			'zero' => [ '0' ],
			'past HTTP date' => [ 'Wed, 21 Oct 2015 07:28:00 GMT' ],
			'relative date' => [ '-1 second' ],
			'invalid' => [ 'invalid' ]
		];
	}

	public function testRun_failedRender_doesNotScheduleUnboundedDelay() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$mockRequest->expects( $this->once() )->method( 'fetchRenderedAWFragment' )->willReturn( [
			'success' => false,
			'value' => [ 'httpStatusCode' => '429' ],
			'retryAfter' => '99999999999999999999999999999999'
		] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );
		$group = $this->createMock( JobQueueGroup::class );
		$group->expects( $this->never() )->method( 'push' );
		$this->setService( 'JobQueueGroup', $group );
		$this->assertTrue( $this->buildJob()->run() );
		$this->assertTrue( $this->buildJob()->run() );
	}

	public function testRun_retryChainSurvivesFreshJobsAndStopsAtLimit() {
		$queued = [];
		$queue = new class( [
			'type' => 'cacheAbstractContentFragment',
			'domain' => 'retry-race-test',
			'idGenerator' => $this->getServiceContainer()->getGlobalIdGenerator()
		] ) extends JobQueueMemory {
			protected function supportsDelayedJobs() {
				return true;
			}
		};
		$group = $this->createMock( JobQueueGroup::class );
		$group->method( 'get' )->willReturn( $queue );
		$group->expects( $this->exactly( 3 ) )->method( 'push' )
			->willReturnCallback( static function ( $job ) use ( &$queued, $queue ) {
				$queue->push( $job );
				$queued[] = $job;
			} );
		$this->setService( 'JobQueueGroup', $group );
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$attempts = 0;
		$mockRequest->expects( $this->exactly( 4 ) )->method( 'fetchRenderedAWFragment' )
			->willReturnCallback( function () use ( &$attempts, $queue ) {
				if ( ++$attempts === 1 ) {
					// A page view queues another job while the first render is in progress.
					$fresh = $this->buildJob();
					$queue->push( $fresh );
					$this->assertTrue( $fresh->run() );
				}
				return [ 'success' => false, 'value' => [ 'httpStatusCode' => '503' ] ];
			} );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$initial = $this->buildJob();
		$this->assertTrue( $initial->run() );
		$this->assertCount( 1, $queued );
		// The real memory queue must retain both the pending ordinary job and the delayed retry.
		$this->assertSame( 2, $queue->getSize() );
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$retry = $queued[$attempt - 1];
			$this->assertSame( $attempt, $retry->getParams()['retryCount'] );
			$this->assertNotSame( $initial->getDeduplicationInfo(), $retry->getDeduplicationInfo() );
			$this->assertTrue( $this->buildJob()->run() );
			$this->assertSame( $attempt, $attempts );
			ConvertibleTimestamp::setFakeTime( $retry->getReleaseTimestamp() );
			$this->assertTrue( $retry->run() );
			// A duplicate delivery of the retry cannot execute the remote call again.
			$this->assertTrue( $retry->run() );
			$this->assertSame( $attempt + 1, $attempts );
		}
		$this->assertCount( 3, $queued );
		$this->assertTrue( $this->buildJob()->run() );
		$this->assertSame( 4, $attempts );
	}

	public function testRun_successfulRetryClearsCooldown() {
		$retry = null;
		$queue = new class( [
			'type' => 'cacheAbstractContentFragment',
			'domain' => 'testwiki',
			'idGenerator' => $this->getServiceContainer()->getGlobalIdGenerator()
		] ) extends JobQueueMemory {
			protected function supportsDelayedJobs() {
				return true;
			}
		};
		$group = $this->createMock( JobQueueGroup::class );
		$group->method( 'get' )->willReturn( $queue );
		$group->expects( $this->once() )->method( 'push' )
			->willReturnCallback( static function ( $job ) use ( &$retry ) {
				$retry = $job;
			} );
		$this->setService( 'JobQueueGroup', $group );
		$request = $this->createMock( AbstractWikiRequest::class );
		$request->expects( $this->exactly( 3 ) )->method( 'fetchRenderedAWFragment' )
			->willReturnOnConsecutiveCalls(
				[ 'success' => false, 'value' => [ 'httpStatusCode' => '503' ] ],
				[ 'success' => true, 'value' => '<b>rendered</b>' ],
				[ 'success' => true, 'value' => '<b>rendered again</b>' ]
			);
		$this->setService( 'AbstractWikiRequest', $request );
		$this->assertTrue( $this->buildJob()->run() );
		$this->assertNotNull( $retry );
		$this->assertTrue( $retry->run() );
		ConvertibleTimestamp::setFakeTime( $retry->getReleaseTimestamp() );
		$this->assertTrue( $retry->run() );
		$this->assertTrue( $retry->run() );
		$this->assertTrue( $this->buildJob()->run() );
	}

	public function testIgnoreDuplicates() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		$this->assertTrue( $job->ignoreDuplicates() );
	}

	public function testAllowRetries() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob();

		$this->assertTrue( $job->allowRetries() );
	}

	public function testGetDeduplicationInfo() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$job = $this->buildJob( [ 'caller' => [ 'name' => 'Reader', 'isNewbie' => false ] ] );

		$info = $job->getDeduplicationInfo();

		// Deduplication should only keep fragment-defining parameters
		$this->assertSame( 'Q42', $info[ 'params' ][ 'qid' ] );
		$this->assertSame( 'Z1002', $info[ 'params' ][ 'language' ] );
		$this->assertArrayHasKey( 'fragment', $info[ 'params' ] );

		// T434284 Assert that date and datetime are not part of the deduplication parameters
		$this->assertArrayNotHasKey( 'date', $info[ 'params' ] );
		$this->assertArrayNotHasKey( 'datetime', $info[ 'params' ] );
		// T449037 The first caller pays for a render that everyone then shares
		$this->assertArrayNotHasKey( 'caller', $info[ 'params' ] );
	}

	public function testDeduplication_identicalCollapses() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		// Should only be called once despite two jobs being pushed
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();

		// Push two jobs with all params identical
		$job1 = $this->buildJob();
		$job2 = $this->buildJob();

		$jobQueueGroup->push( $job1 );
		$jobQueueGroup->push( $job2 );

		// Queue should have deduplicated them to a single job
		$this->assertSame( 1, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );

		// Run and verify the queue is drained
		$this->runJobs( [ 'maxJobs' => 2 ], [ 'type' => 'cacheAbstractContentFragment' ] );
		$this->assertSame( 0, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );
	}

	public function testDeduplication_sameFragmentCollapses() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		// Should only be called once despite two jobs being pushed
		$mockRequest->expects( $this->once() )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();

		// Push two jobs with identical fragment-defining params but different cache keys
		$job1 = $this->buildJob();
		$job2 = $this->buildJob( [ 'fragmentKey' => 'different-fragment-key' ] );

		$jobQueueGroup->push( $job1 );
		$jobQueueGroup->push( $job2 );

		// Queue should have deduplicated them to a single job
		$this->assertSame( 1, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );

		// Run and verify the queue is drained
		$this->runJobs( [ 'maxJobs' => 2 ], [ 'type' => 'cacheAbstractContentFragment' ] );
		$this->assertSame( 0, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );
	}

	public function testDeduplication_differentFragmentKeepsBoth() {
		$mockRequest = $this->createMock( AbstractWikiRequest::class );
		// Should be called twice — once per distinct fragment
		$mockRequest->expects( $this->exactly( 2 ) )
			->method( 'fetchRenderedAWFragment' )
			->willReturn( [ 'success' => true, 'value' => '<b>rendered</b>' ] );
		$this->setService( 'AbstractWikiRequest', $mockRequest );

		$jobQueueGroup = $this->getServiceContainer()->getJobQueueGroup();

		$job1 = $this->buildJob();
		$job2 = $this->buildJob( [ 'qid' => 'Q99' ] );

		$jobQueueGroup->push( $job1 );
		$jobQueueGroup->push( $job2 );

		// Different QIDs mean different deduplication keys — both should be queued
		$this->assertSame( 2, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );

		// Run both
		$this->runJobs( [ 'maxJobs' => 2 ], [ 'type' => 'cacheAbstractContentFragment' ] );
		$this->assertSame( 0, $jobQueueGroup->getQueueSizes()[ 'cacheAbstractContentFragment' ] );
	}
}
