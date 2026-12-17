<?php

declare (strict_types = 1);

namespace Drupal\konsolifin_term_page;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use GuzzleHttp\ClientInterface;

/**
 * Service for fetching most discussed games from Google Analytics 4.
 *
 * Uses the GA4 Data API (runReport) with a service account. The forum thread
 * ID is read from a custom dimension that contains only the thread ID.
 */
class GoogleAnalyticsService {

  /**
   * GA4 Data API endpoint template.
   */
  const API_URL = 'https://analyticsdata.googleapis.com/v1beta/properties/%s:runReport';

  /**
   * OAuth scope needed for reading GA4 reports.
   */
  const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

  /**
   * Default OAuth token endpoint, used if the key file does not provide one.
   */
  const TOKEN_URI = 'https://oauth2.googleapis.com/token';

  /**
   * The metric used to rank threads.
   */
  const METRIC = 'screenPageViews';

  /**
   * Maximum number of thread rows requested from GA.
   */
  const ROW_LIMIT = 100;

  /**
   * Default date range length in days.
   */
  const DEFAULT_DAYS = 7;

  /**
   * The logger channel.
   */
  protected LoggerChannelInterface $logger;

  /**
   * Constructs a GoogleAnalyticsService object.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend, used for storing the OAuth access token.
   */
  public function __construct(
    protected readonly ClientInterface $httpClient,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly ConfigFactoryInterface $configFactory,
    LoggerChannelFactoryInterface $loggerFactory,
    protected readonly CacheBackendInterface $cache,
  ) {
    $this->logger = $loggerFactory->get('konsolifin_term_page');
  }

  /**
   * Whether the Google Analytics settings are filled in.
   */
  public function isConfigured(): bool {
    $config = $this->configFactory->get('konsolifin_term_page.games_page_settings');
    return ! empty($config->get('ga_property_id'))
      && ! empty($config->get('ga_thread_dimension'))
      && ! empty($config->get('ga_service_account_key'));
  }

  /**
   * Fetches most discussed games from Google Analytics and maps to peli terms.
   *
   * @return array
   *   Array of game entries, each with 'name', 'url', 'view_count'.
   *   Ordered by view_count descending. Empty array on error.
   */
  public function getMostDiscussedGames(): array {
    try {
      if (! $this->isConfigured()) {
        $this->logger->warning('Google Analytics property ID, thread dimension or service account key is not configured.');
        return [];
      }

      $threadViewCounts = $this->fetchTopThreads(self::ROW_LIMIT);
      if (empty($threadViewCounts)) {
        return [];
      }

      return $this->mapThreadsToGames($threadViewCounts);
    } catch (\Throwable $e) {
      $this->logger->warning('Failed to fetch most discussed games from Google Analytics: @message', [
        '@message' => $e->getMessage(),
      ]);
      return [];
    }
  }

  /**
   * Fetches the most viewed forum threads from Google Analytics.
   *
   * Unlike getMostDiscussedGames(), errors are thrown to the caller, so that
   * the admin form can show what went wrong.
   *
   * @param int $limit
   *   Maximum number of threads to return.
   *
   * @return array
   *   Array of [thread_id => view_count] pairs, most viewed first, using the
   *   saved date range.
   *
   * @throws \RuntimeException
   *   If the settings are missing or invalid.
   * @throws \Throwable
   *   On HTTP or response decoding errors.
   */
  public function fetchTopThreads(int $limit): array {
    if (! $this->isConfigured()) {
      throw new \RuntimeException('Google Analytics property ID, thread dimension or service account key is not configured.');
    }

    $config     = $this->configFactory->get('konsolifin_term_page.games_page_settings');
    $propertyId = trim((string) $config->get('ga_property_id'));
    $dimension  = trim((string) $config->get('ga_thread_dimension'));
    $days       = (int) ($config->get('ga_date_range_days') ?: self::DEFAULT_DAYS);
    $key        = json_decode((string) $config->get('ga_service_account_key'), TRUE, 512, JSON_THROW_ON_ERROR);

    if (! is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
      throw new \RuntimeException('Google Analytics service account key is invalid.');
    }

    $accessToken = $this->getAccessToken($key);
    return $this->fetchThreadViewCounts($accessToken, $propertyId, $dimension, max(1, $days), max(1, $limit));
  }

  /**
   * Returns an OAuth access token for the service account, cached.
   *
   * @param array $key
   *   The decoded service account key file.
   *
   * @return string
   *   The access token.
   */
  private function getAccessToken(array $key): string {
    $cid = 'konsolifin_term_page:ga_token:' . hash('sha256', $key['client_email'] . ($key['private_key_id'] ?? ''));
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    $tokenUri = $key['token_uri'] ?? self::TOKEN_URI;
    $now      = time();
    $header   = ['alg' => 'RS256', 'typ' => 'JWT'];
    if (! empty($key['private_key_id'])) {
      $header['kid'] = $key['private_key_id'];
    }
    $claims = [
      'iss'   => $key['client_email'],
      'scope' => self::SCOPE,
      'aud'   => $tokenUri,
      'iat'   => $now,
      'exp'   => $now + 3600,
    ];

    $unsigned = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR))
      . '.' . $this->base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));

    $privateKey = openssl_pkey_get_private($key['private_key']);
    if ($privateKey === FALSE || ! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
      throw new \RuntimeException('Could not sign the JWT with the service account private key.');
    }
    $jwt = $unsigned . '.' . $this->base64UrlEncode($signature);

    $response = $this->httpClient->request('POST', $tokenUri, [
      'form_params' => [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion'  => $jwt,
      ],
      'timeout'     => 10,
    ]);

    $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);
    if (! is_array($data) || empty($data['access_token']) || ! is_string($data['access_token'])) {
      throw new \RuntimeException('Token endpoint did not return an access token.');
    }

    $expiresIn = (int) ($data['expires_in'] ?? 3600);
    $this->cache->set($cid, $data['access_token'], $now + max(60, $expiresIn - 60));

    return $data['access_token'];
  }

  /**
   * Queries the GA4 Data API for the most viewed forum threads.
   *
   * @param string $accessToken
   *   OAuth access token.
   * @param string $propertyId
   *   The GA4 property ID (numeric).
   * @param string $dimension
   *   The API name of the thread ID custom dimension, e.g.
   *   "customEvent:thread_id".
   * @param int $days
   *   How many days back to look.
   * @param int $limit
   *   Maximum number of rows to request.
   *
   * @return array
   *   Array of [thread_id => view_count] pairs.
   */
  private function fetchThreadViewCounts(string $accessToken, string $propertyId, string $dimension, int $days, int $limit = self::ROW_LIMIT): array {
    $response = $this->httpClient->request('POST', sprintf(self::API_URL, rawurlencode($propertyId)), [
      'headers' => [
        'Authorization' => 'Bearer ' . $accessToken,
      ],
      'json'    => [
        'dateRanges'      => [
          ['startDate' => $days . 'daysAgo', 'endDate' => 'today'],
        ],
        'dimensions'      => [
          ['name' => $dimension],
        ],
        'metrics'         => [
          ['name' => self::METRIC],
        ],
        'dimensionFilter' => [
          'notExpression' => [
            'filter' => [
              'fieldName'    => $dimension,
              'inListFilter' => ['values' => ['', '(not set)']],
            ],
          ],
        ],
        'orderBys'        => [
          ['metric' => ['metricName' => self::METRIC], 'desc' => TRUE],
        ],
        'limit'           => $limit,
      ],
      'timeout' => 10,
    ]);

    $data = json_decode((string) $response->getBody(), TRUE, 512, JSON_THROW_ON_ERROR);

    if (! is_array($data) || empty($data['rows']) || ! is_array($data['rows'])) {
      return [];
    }

    $threadViewCounts = [];
    foreach ($data['rows'] as $row) {
      $threadId = trim((string) ($row['dimensionValues'][0]['value'] ?? ''));
      $views    = $row['metricValues'][0]['value'] ?? NULL;
      if ($threadId === '' || ! ctype_digit($threadId) || ! is_numeric($views)) {
        continue;
      }
      $threadViewCounts[$threadId] = ($threadViewCounts[$threadId] ?? 0) + (int) $views;
    }

    return $threadViewCounts;
  }

  /**
   * Base64url-encodes a string without padding.
   */
  private function base64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
  }

  /**
   * Maps thread IDs to published peli terms via field_forum_ketju.
   *
   * @param array $threadViewCounts
   *   Array of [thread_id => view_count].
   *
   * @return array
   *   Array of game entries with 'name', 'url', 'view_count'.
   *   Sorted by view_count descending.
   */
  private function mapThreadsToGames(array $threadViewCounts): array {
    $termStorage = $this->entityTypeManager->getStorage('taxonomy_term');
    $threadIds   = array_keys($threadViewCounts);

    $tids = $termStorage->getQuery()
      ->condition('vid', 'peli')
      ->condition('field_forum_ketju', $threadIds, 'IN')
      ->condition('status', 1)
      ->accessCheck(FALSE)
      ->execute();

    if (empty($tids)) {
      return [];
    }

    $terms   = $termStorage->loadMultiple($tids);
    $results = [];

    // Load the fallback media entity and extract its file URI.
    $fallbackMedia = $this->entityTypeManager->getStorage('media')->load(10);
    $fallbackImage = null;
    if ($fallbackMedia && $fallbackMedia->hasField('field_media_image') && ! $fallbackMedia->get('field_media_image')->isEmpty()) {
      $fallbackFile = $fallbackMedia->get('field_media_image')->entity;
      if ($fallbackFile) {
        $imageStyle = $this->entityTypeManager->getStorage('image_style')->load('game_hero_thumbnail');
        if ($imageStyle) {
          $fallbackImage = [
            '#theme' => 'image',
            '#uri'   => $imageStyle->buildUrl($fallbackFile->getFileUri()),
            '#alt'   => "Pelin otsikkokuva ei saatavilla",
          ];
        }
      }
    }

    foreach ($terms as $term) {
      $heroImage     = null;
      $forumThreadId = $term->get('field_forum_ketju')->value;
      if ($forumThreadId && isset($threadViewCounts[$forumThreadId])) {
        $mediaEntity = $term->get('field_hero_kuva')->entity;
        if ($mediaEntity && $mediaEntity->hasField('field_media_image') && ! $mediaEntity->get('field_media_image')->isEmpty()) {
          $fileEntity = $mediaEntity->get('field_media_image')->entity;
          if ($fileEntity) {
            $imageStyle = $this->entityTypeManager->getStorage('image_style')->load('game_hero_thumbnail');
            if ($imageStyle) {
              $heroImage = [
                '#theme' => 'image',
                '#uri'   => $imageStyle->buildUrl($fileEntity->getFileUri()),
                '#alt'   => $mediaEntity->get('field_media_image')->alt ?? "Pelin otsikkokuva",
              ];
            }
          }
        }

        if (! $heroImage && $fallbackImage) { // Fallback to fallback image if no valid image was found
          $heroImage = $fallbackImage;
        }
      }

      $results[] = [
        'name'            => $term->getName(),
        'url'             => $term->toUrl()->toString(),
        'hero_image'      => $heroImage,
        'forum_thread_id' => $term->get('field_forum_ketju')->value,
        'view_count'      => $threadViewCounts[$forumThreadId],
      ];
    }

    // Sort by view_count descending.
    usort($results, function (array $a, array $b): int {
      return $b['view_count'] <=> $a['view_count'];
    });
    
    // Only return the first 10 results.
    $results = array_slice($results, 0, 10);

    return $results;
  }

}
