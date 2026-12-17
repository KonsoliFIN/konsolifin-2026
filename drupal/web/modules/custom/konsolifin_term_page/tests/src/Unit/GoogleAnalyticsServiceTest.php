<?php

declare(strict_types=1);

// Feature: games-page, Property 3: GA thread-to-game mapping excludes unmatched and unpublished terms

namespace Drupal\Tests\konsolifin_term_page\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\konsolifin_term_page\GoogleAnalyticsService;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * Property test: GA thread-to-game mapping excludes unmatched and unpublished terms.
 *
 * For any set of thread ID → view count pairs from Google Analytics and any set of peli
 * terms (with varying field_forum_ketju values and statuses),
 * GoogleAnalyticsService::mapThreadsToGames() must return an array where:
 * (a) every entry corresponds to a published peli term whose field_forum_ketju
 *     matches a thread ID from the input,
 * (b) no entry corresponds to an unpublished term or a term without a matching
 *     thread ID, and
 * (c) entries are ordered by view_count descending.
 *
 * **Validates: Requirements 6.4, 6.5, 6.7**
 *
 * @group konsolifin_term_page
 */
class GoogleAnalyticsServiceTest extends TestCase {

  /**
   * Data provider generating random thread view counts and peli term sets.
   *
   * Each dataset contains:
   * - threadViewCounts: array of [thread_id => view_count]
   * - termSpecs: array of term specs with tid, name, url, forum_thread_id, status
   */
  public static function randomThreadToGameMappingProvider(): \Generator {
    $seed = crc32('ga_thread_to_game_mapping_property_' . date('Y-m-d'));
    mt_srand($seed);

    for ($i = 0; $i < 100; $i++) {
      // Generate random thread_id → view_count map (1-8 threads).
      $threadCount = mt_rand(1, 8);
      $threadViewCounts = [];
      for ($t = 0; $t < $threadCount; $t++) {
        $threadId = (string) mt_rand(1000, 9999);
        $viewCount = mt_rand(1, 50000);
        $threadViewCounts[$threadId] = $viewCount;
      }

      // Generate random peli term specs (1-10 terms).
      $termCount = mt_rand(1, 10);
      $termSpecs = [];
      $threadIds = array_keys($threadViewCounts);

      for ($j = 0; $j < $termCount; $j++) {
        $tid = mt_rand(1, 9999);
        $name = 'Game ' . mt_rand(1000, 9999) . ' ' . chr(mt_rand(65, 90));
        $url = '/taxonomy/term/' . $tid;
        $status = mt_rand(0, 1);

        // ~60% chance of having a matching thread ID, ~20% non-matching, ~20% empty.
        $roll = mt_rand(1, 10);
        if ($roll <= 6 && !empty($threadIds)) {
          // Pick a random thread ID from the input set (always string).
          $forumThreadId = (string) $threadIds[mt_rand(0, count($threadIds) - 1)];
        }
        elseif ($roll <= 8) {
          // Non-matching thread ID (always string).
          $forumThreadId = (string) mt_rand(90000, 99999);
        }
        else {
          // No forum thread ID.
          $forumThreadId = NULL;
        }

        $termSpecs[] = [
          'tid' => $tid,
          'name' => $name,
          'url' => $url,
          'forum_thread_id' => $forumThreadId,
          'status' => $status,
        ];
      }

      $matchedCount = count(array_filter($termSpecs, fn($t) =>
        $t['status'] === 1 && $t['forum_thread_id'] !== NULL && isset($threadViewCounts[$t['forum_thread_id']])
      ));

      yield "dataset #{$i} ({$threadCount} threads, {$termCount} terms, {$matchedCount} expected matches)" => [
        $threadViewCounts,
        $termSpecs,
      ];
    }
  }


  /**
   * Tests that mapThreadsToGames() correctly filters and orders results.
   *
   * **Validates: Requirements 6.4, 6.5, 6.7**
   */
  #[DataProvider('randomThreadToGameMappingProvider')]
  public function testMappingExcludesInvalid(array $threadViewCounts, array $termSpecs): void {
    // Determine which terms should be returned by the entity query.
    // The entity query filters: vid=peli, field_forum_ketju IN thread_ids, status=1.
    // So only published terms with a matching forum thread ID should be loaded.
    $threadIds = array_keys($threadViewCounts);

    $publishedMatchingSpecs = array_filter($termSpecs, fn($spec) =>
      $spec['status'] === 1
      && $spec['forum_thread_id'] !== NULL
      && in_array($spec['forum_thread_id'], $threadIds, TRUE)
    );

    // Build term mocks for the terms that the entity query would return.
    $termMocks = [];
    foreach ($publishedMatchingSpecs as $spec) {
      $termMocks[$spec['tid']] = $this->buildTermMock(
        $spec['name'],
        $spec['url'],
        $spec['forum_thread_id'],
      );
    }

    // The entity query returns the tids of matching terms.
    $matchedTids = array_keys($termMocks);

    // Build the query mock chain.
    $queryMock = $this->createMock(QueryInterface::class);
    $queryMock->method('condition')->willReturnSelf();
    $queryMock->method('accessCheck')->willReturnSelf();
    $queryMock->method('execute')->willReturn(array_combine($matchedTids, $matchedTids) ?: []);

    // Build the term storage mock.
    $termStorageMock = $this->createMock(EntityStorageInterface::class);
    $termStorageMock->method('getQuery')->willReturn($queryMock);
    $termStorageMock->method('loadMultiple')->willReturn($termMocks);

    // Build the entity type manager mock.
    $entityTypeManagerMock = $this->createStub(EntityTypeManagerInterface::class);
    $entityTypeManagerMock->method('getStorage')->willReturn($termStorageMock);

    // Build minimal stubs for the other dependencies.
    $httpClientMock = $this->createStub(ClientInterface::class);
    $configMock = $this->createStub(ImmutableConfig::class);
    $configFactoryMock = $this->createStub(ConfigFactoryInterface::class);
    $configFactoryMock->method('get')->willReturn($configMock);
    $loggerMock = $this->createStub(LoggerChannelInterface::class);
    $loggerFactoryMock = $this->createStub(LoggerChannelFactoryInterface::class);
    $loggerFactoryMock->method('get')->willReturn($loggerMock);

    // Instantiate the service and call mapThreadsToGames via reflection.
    $service = new GoogleAnalyticsService(
      $httpClientMock,
      $entityTypeManagerMock,
      $configFactoryMock,
      $loggerFactoryMock,
      $this->createStub(CacheBackendInterface::class),
    );

    $reflection = new \ReflectionMethod($service, 'mapThreadsToGames');
    $reflection->setAccessible(TRUE);
    $result = $reflection->invoke($service, $threadViewCounts);

    // (a) Every result entry corresponds to a published peli term whose
    //     field_forum_ketju matches a thread ID from the input.
    foreach ($result as $idx => $entry) {
      $this->assertArrayHasKey('name', $entry, "Entry {$idx} must have a 'name' key.");
      $this->assertArrayHasKey('url', $entry, "Entry {$idx} must have a 'url' key.");
      $this->assertArrayHasKey('view_count', $entry, "Entry {$idx} must have a 'view_count' key.");

      // Find the matching spec by name.
      $matchingSpec = NULL;
      foreach ($publishedMatchingSpecs as $spec) {
        if ($spec['name'] === $entry['name'] && $spec['url'] === $entry['url']) {
          $matchingSpec = $spec;
          break;
        }
      }

      $this->assertNotNull(
        $matchingSpec,
        "Entry {$idx} (name={$entry['name']}) must correspond to a published term with a matching thread ID.",
      );

      // Verify the view_count matches the thread's view count.
      $this->assertSame(
        $threadViewCounts[$matchingSpec['forum_thread_id']],
        $entry['view_count'],
        "Entry {$idx} view_count must match the thread view count.",
      );
    }

    // (b) No entry corresponds to an unpublished term or a term without a
    //     matching thread ID.
    $resultNames = array_column($result, 'name');
    foreach ($termSpecs as $spec) {
      if ($spec['status'] === 0 || $spec['forum_thread_id'] === NULL || !in_array($spec['forum_thread_id'], $threadIds, TRUE)) {
        $this->assertNotContains(
          $spec['name'],
          $resultNames,
          "Unpublished or unmatched term '{$spec['name']}' must not appear in results.",
        );
      }
    }

    // (c) Entries are ordered by view_count descending.
    for ($k = 1; $k < count($result); $k++) {
      $this->assertGreaterThanOrEqual(
        $result[$k]['view_count'],
        $result[$k - 1]['view_count'],
        sprintf(
          'Entry %d (view_count=%d) must not come after entry %d (view_count=%d) — results must be sorted by view_count DESC.',
          $k - 1,
          $result[$k - 1]['view_count'],
          $k,
          $result[$k]['view_count'],
        ),
      );
    }
  }

  /**
   * Builds a mock taxonomy term for testing mapThreadsToGames().
   *
   * @param string $name
   *   The term name.
   * @param string $url
   *   The URL string the term should return.
   * @param string|null $forumThreadId
   *   The field_forum_ketju value.
   *
   * @return \Drupal\taxonomy\TermInterface
   *   A mock TermInterface.
   */
  private function buildTermMock(string $name, string $url, string|int|null $forumThreadId): \Drupal\taxonomy\TermInterface {
    $urlString = $url;
    $urlStub = new class($urlString) {
      public function __construct(private string $urlString) {}
      public function toString(): string { return $this->urlString; }
    };

    // Stub the field_forum_ketju field item list.
    $forumFieldStub = $this->createStub(\Drupal\Core\Field\FieldItemListInterface::class);
    $forumThreadIdStr = $forumThreadId !== NULL ? (string) $forumThreadId : NULL;
    $forumFieldStub->method('__get')->willReturnCallback(function (string $property) use ($forumThreadIdStr) {
      if ($property === 'value') {
        return $forumThreadIdStr;
      }
      return NULL;
    });

    // Stub the TermInterface.
    $termMock = $this->createStub(\Drupal\taxonomy\TermInterface::class);
    $termMock->method('getName')->willReturn($name);
    $termMock->method('toUrl')->willReturn($urlStub);
    $termMock->method('get')->willReturnCallback(function (string $fieldName) use ($forumFieldStub) {
      if ($fieldName === 'field_forum_ketju') {
        return $forumFieldStub;
      }
      return $this->createStub(\Drupal\Core\Field\FieldItemListInterface::class);
    });

    return $termMock;
  }

  /**
   * A test RSA private key in PEM format, generated once per test run.
   */
  private static ?string $privateKeyPem = NULL;

  /**
   * Returns a service account key JSON with a freshly generated RSA key.
   */
  private static function validServiceAccountKey(): string {
    if (self::$privateKeyPem === NULL) {
      $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      openssl_pkey_export($key, $pem);
      self::$privateKeyPem = $pem;
    }
    return json_encode([
      'type' => 'service_account',
      'client_email' => 'reader@example.iam.gserviceaccount.com',
      'private_key_id' => 'abc123',
      'private_key' => self::$privateKeyPem,
      'token_uri' => 'https://oauth2.example.com/token',
    ]);
  }

  /**
   * Builds a config factory stub returning the given settings.
   */
  private function buildConfigFactory(array $settings): ConfigFactoryInterface {
    $configMock = $this->createStub(ImmutableConfig::class);
    $configMock->method('get')->willReturnCallback(fn(string $key) => $settings[$key] ?? NULL);
    $configFactoryMock = $this->createStub(ConfigFactoryInterface::class);
    $configFactoryMock->method('get')->willReturn($configMock);
    return $configFactoryMock;
  }

  /**
   * Builds a response stub with the given body.
   */
  private function buildResponse(string $body): ResponseInterface {
    return new Response(200, [], $body);
  }

  /**
   * Builds the service with the given collaborators.
   */
  private function buildService(
    ClientInterface $httpClient,
    ConfigFactoryInterface $configFactory,
    ?EntityTypeManagerInterface $entityTypeManager = NULL,
    ?CacheBackendInterface $cache = NULL,
  ): GoogleAnalyticsService {
    $loggerFactoryMock = $this->createStub(LoggerChannelFactoryInterface::class);
    $loggerFactoryMock->method('get')->willReturn($this->createStub(LoggerChannelInterface::class));
    return new GoogleAnalyticsService(
      $httpClient,
      $entityTypeManager ?? $this->createStub(EntityTypeManagerInterface::class),
      $configFactory,
      $loggerFactoryMock,
      $cache ?? $this->createStub(CacheBackendInterface::class),
    );
  }

  // Feature: games-page, Property 4: GA service handles errors gracefully

  /**
   * Data provider generating error scenarios for GoogleAnalyticsService.
   *
   * **Validates: Requirements 6.8, 7.4**
   */
  public static function errorScenariosProvider(): \Generator {
    $errorTypes = [
      'missing_property_id',
      'missing_dimension',
      'missing_key',
      'key_not_json',
      'key_without_private_key',
      'key_with_invalid_private_key',
      'token_request_exception',
      'token_connect_exception',
      'token_malformed_json',
      'token_without_access_token',
      'report_transfer_exception',
      'report_malformed_json',
      'report_non_array_json',
      'report_without_rows',
      'report_rows_with_non_numeric_ids',
    ];
    foreach ($errorTypes as $errorType) {
      yield $errorType => [$errorType];
    }
  }

  /**
   * Tests that getMostDiscussedGames() returns [] and never throws on errors.
   *
   * **Validates: Requirements 6.8, 7.4**
   */
  #[DataProvider('errorScenariosProvider')]
  public function testErrorReturnsEmpty(string $errorType): void {
    $settings = [
      'ga_property_id' => '123456789',
      'ga_thread_dimension' => 'customEvent:thread_id',
      'ga_service_account_key' => self::validServiceAccountKey(),
      'ga_date_range_days' => 7,
    ];

    switch ($errorType) {
      case 'missing_property_id':
        $settings['ga_property_id'] = '';
        break;

      case 'missing_dimension':
        $settings['ga_thread_dimension'] = NULL;
        break;

      case 'missing_key':
        $settings['ga_service_account_key'] = '';
        break;

      case 'key_not_json':
        $settings['ga_service_account_key'] = '{not json';
        break;

      case 'key_without_private_key':
        $settings['ga_service_account_key'] = json_encode(['client_email' => 'a@b.c']);
        break;

      case 'key_with_invalid_private_key':
        $settings['ga_service_account_key'] = json_encode(['client_email' => 'a@b.c', 'private_key' => 'garbage']);
        break;
    }

    $tokenBody = json_encode(['access_token' => 'tok', 'expires_in' => 3600]);
    $reportBody = json_encode(['rows' => [
      ['dimensionValues' => [['value' => '123']], 'metricValues' => [['value' => '10']]],
    ]]);

    $httpClientMock = $this->createStub(ClientInterface::class);
    $httpClientMock->method('request')->willReturnCallback(
      function (string $method, string $uri) use ($errorType, $tokenBody, $reportBody) {
        $isToken = str_contains($uri, 'oauth2');
        if ($isToken) {
          return match ($errorType) {
            'token_request_exception' => throw new RequestException('Timed out', new Request('POST', $uri)),
            'token_connect_exception' => throw new ConnectException('Could not resolve host', new Request('POST', $uri)),
            'token_malformed_json' => $this->buildResponse('{invalid'),
            'token_without_access_token' => $this->buildResponse('{"error":"invalid_grant"}'),
            default => $this->buildResponse($tokenBody),
          };
        }
        return match ($errorType) {
          'report_transfer_exception' => throw new TransferException('Transfer failed'),
          'report_malformed_json' => $this->buildResponse('{[}]'),
          'report_non_array_json' => $this->buildResponse('"a string"'),
          'report_without_rows' => $this->buildResponse('{"rowCount":0}'),
          'report_rows_with_non_numeric_ids' => $this->buildResponse(json_encode(['rows' => [
            ['dimensionValues' => [['value' => '(not set)']], 'metricValues' => [['value' => '5']]],
            ['dimensionValues' => [['value' => 'abc']], 'metricValues' => [['value' => '5']]],
          ]])),
          default => $this->buildResponse($reportBody),
        };
      },
    );

    $service = $this->buildService($httpClientMock, $this->buildConfigFactory($settings));
    $result = $service->getMostDiscussedGames();

    $this->assertSame([], $result, "getMostDiscussedGames() must return an empty array for error type '{$errorType}'.");
  }

  /**
   * Tests isConfigured() against the required settings.
   */
  public function testIsConfigured(): void {
    $httpClient = $this->createStub(ClientInterface::class);
    $complete = [
      'ga_property_id' => '1',
      'ga_thread_dimension' => 'customEvent:thread_id',
      'ga_service_account_key' => '{}',
    ];
    $this->assertTrue($this->buildService($httpClient, $this->buildConfigFactory($complete))->isConfigured());
    foreach (array_keys($complete) as $key) {
      $partial = $complete;
      $partial[$key] = '';
      $this->assertFalse($this->buildService($httpClient, $this->buildConfigFactory($partial))->isConfigured(), "Missing {$key} must not count as configured.");
    }
  }

  /**
   * Tests the token exchange and the runReport request/response handling.
   */
  public function testFetchesThreadViewCountsFromReport(): void {
    $settings = [
      'ga_property_id' => '123456789',
      'ga_thread_dimension' => 'customEvent:thread_id',
      'ga_service_account_key' => self::validServiceAccountKey(),
      'ga_date_range_days' => 14,
    ];

    $requests = [];
    $httpClientMock = $this->createMock(ClientInterface::class);
    $httpClientMock->expects($this->exactly(2))->method('request')->willReturnCallback(
      function (string $method, string $uri, array $options) use (&$requests) {
        $requests[] = [$method, $uri, $options];
        if ($uri === 'https://oauth2.example.com/token') {
          return $this->buildResponse(json_encode(['access_token' => 'the-token', 'expires_in' => 3600]));
        }
        return $this->buildResponse(json_encode(['rows' => [
          ['dimensionValues' => [['value' => '555']], 'metricValues' => [['value' => '42']]],
          ['dimensionValues' => [['value' => '777']], 'metricValues' => [['value' => '7']]],
          ['dimensionValues' => [['value' => '(not set)']], 'metricValues' => [['value' => '1000']]],
        ]]));
      },
    );

    $cacheMock = $this->createMock(CacheBackendInterface::class);
    $cacheMock->method('get')->willReturn(FALSE);
    $cacheMock->expects($this->once())->method('set')
      ->with($this->stringStartsWith('konsolifin_term_page:ga_token:'), 'the-token', $this->greaterThan(time()));

    $service = $this->buildService($httpClientMock, $this->buildConfigFactory($settings), NULL, $cacheMock);

    // Call the private steps directly so the entity mapping is not involved.
    $key = json_decode($settings['ga_service_account_key'], TRUE);
    $token = (new \ReflectionMethod($service, 'getAccessToken'))->invoke($service, $key);
    $this->assertSame('the-token', $token);

    $counts = (new \ReflectionMethod($service, 'fetchThreadViewCounts'))
      ->invoke($service, $token, '123456789', 'customEvent:thread_id', 14);
    $this->assertSame(['555' => 42, '777' => 7], $counts);

    // Token request: a signed JWT bearer assertion.
    [$method, $uri, $options] = $requests[0];
    $this->assertSame('POST', $method);
    $this->assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $options['form_params']['grant_type']);
    [$h, $c, $sig] = explode('.', $options['form_params']['assertion']);
    $claims = json_decode(base64_decode(strtr($c, '-_', '+/')), TRUE);
    $this->assertSame('reader@example.iam.gserviceaccount.com', $claims['iss']);
    $this->assertSame('https://oauth2.example.com/token', $claims['aud']);
    $this->assertSame(GoogleAnalyticsService::SCOPE, $claims['scope']);
    $publicKey = openssl_pkey_get_details(openssl_pkey_get_private(self::$privateKeyPem))['key'];
    $this->assertSame(1, openssl_verify("{$h}.{$c}", base64_decode(strtr($sig, '-_', '+/')), $publicKey, OPENSSL_ALGO_SHA256));

    // Report request.
    [$method, $uri, $options] = $requests[1];
    $this->assertSame('POST', $method);
    $this->assertSame('https://analyticsdata.googleapis.com/v1beta/properties/123456789:runReport', $uri);
    $this->assertSame('Bearer the-token', $options['headers']['Authorization']);
    $this->assertSame([['name' => 'customEvent:thread_id']], $options['json']['dimensions']);
    $this->assertSame('14daysAgo', $options['json']['dateRanges'][0]['startDate']);
  }

  /**
   * Tests that a cached access token is reused without a token request.
   */
  public function testUsesCachedAccessToken(): void {
    $httpClientMock = $this->createMock(ClientInterface::class);
    $httpClientMock->expects($this->never())->method('request');

    $cacheMock = $this->createStub(CacheBackendInterface::class);
    $cacheMock->method('get')->willReturn((object) ['data' => 'cached-token']);

    $service = $this->buildService($httpClientMock, $this->buildConfigFactory([]), NULL, $cacheMock);
    $key = json_decode(self::validServiceAccountKey(), TRUE);
    $token = (new \ReflectionMethod($service, 'getAccessToken'))->invoke($service, $key);

    $this->assertSame('cached-token', $token);
  }

  /**
   * Tests that fetchTopThreads() throws when the settings are missing.
   */
  public function testFetchTopThreadsThrowsWhenNotConfigured(): void {
    $httpClientMock = $this->createMock(ClientInterface::class);
    $httpClientMock->expects($this->never())->method('request');
    $service = $this->buildService($httpClientMock, $this->buildConfigFactory([]));

    $this->expectException(\RuntimeException::class);
    $service->fetchTopThreads(50);
  }

  /**
   * Tests that fetchTopThreads() requests the given number of rows.
   */
  public function testFetchTopThreadsUsesLimit(): void {
    $settings = [
      'ga_property_id' => '123456789',
      'ga_thread_dimension' => 'customEvent:thread_id',
      'ga_service_account_key' => self::validServiceAccountKey(),
    ];

    $reportOptions = NULL;
    $httpClientMock = $this->createStub(ClientInterface::class);
    $httpClientMock->method('request')->willReturnCallback(
      function (string $method, string $uri, array $options) use (&$reportOptions) {
        if (str_contains($uri, 'oauth2')) {
          return $this->buildResponse(json_encode(['access_token' => 'tok', 'expires_in' => 3600]));
        }
        $reportOptions = $options;
        return $this->buildResponse(json_encode(['rows' => [
          ['dimensionValues' => [['value' => '1']], 'metricValues' => [['value' => '3']]],
        ]]));
      },
    );
    $cache = $this->createStub(CacheBackendInterface::class);
    $cache->method('get')->willReturn(FALSE);

    $service = $this->buildService($httpClientMock, $this->buildConfigFactory($settings), NULL, $cache);

    $this->assertSame([1 => 3], $service->fetchTopThreads(50));
    $this->assertSame(50, $reportOptions['json']['limit']);
    $this->assertSame('7daysAgo', $reportOptions['json']['dateRanges'][0]['startDate']);
  }

}
