<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\HubSpot;

use InvalidArgumentException;
use JsonException;
use Nowo\CrmKitBundle\Application\HubSpot\HubSpotException;
use Nowo\CrmKitBundle\Application\HubSpot\Port\HubSpotReaderInterface;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotActivity;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotCatalog;
use Nowo\CrmKitBundle\Domain\Enum\HubSpotObject;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotAssociation;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotCatalogItem;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotCatalogPage;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotEngagement;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotEngagementPage;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotIdPage;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotList;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotOwner;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotOwnerPage;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotPage;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotProperty;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotRecord;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotTeam;
use Nowo\CrmKitBundle\Domain\Read\HubSpot\HubSpotTokenInfo;
use Nowo\CrmKitBundle\Domain\Value\EmailAddress;
use Nowo\CrmKitBundle\Domain\Value\HubSpotAccountId;
use Nowo\CrmKitBundle\Domain\Value\HubSpotCursor;
use Nowo\CrmKitBundle\Domain\Value\HubSpotKey;
use Nowo\CrmKitBundle\Domain\Value\HubSpotObjectId;
use Nowo\CrmKitBundle\Domain\Value\HubSpotToken;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function json_decode;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rawurlencode;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * {@see HubSpotReaderInterface} over HubSpot's CRM API (0.10.0, design section 9). Only the constant base URL
 * {@see self::BASE_URL} is called, with paths built from enums and validated ids (URL-encoded); `paging.next.link` is
 * ignored and only `paging.next.after` is kept, as a {@see HubSpotCursor}; redirects are errors. Bodies are read up to
 * `max_response_bytes` while streaming, decoded with a depth of 32 and mapped field by field into read models;
 * unknown fields are dropped and an unexpected shape is `hubspot_bad_response`. The token goes into the
 * `Authorization` header of one request only; failures carry a code and a status, never HubSpot's text. Stateless.
 *
 * @internal
 */
final readonly class HttpHubSpotReader implements HubSpotReaderInterface
{
    /** The only host the kit calls. */
    public const BASE_URL = 'https://api.hubapi.com';

    /** HubSpot's member kinds of lists (`objectTypeId`). */
    private const LIST_OBJECTS = ['0-1' => HubSpotObject::Contact, '0-2' => HubSpotObject::Company];

    /**
     * The smallest request of an endpoint that needs each read scope (design addendum 2026-11-23: service keys have no
     * scope-listing endpoint, so a 403 here means the scope is missing). Associations need no scope of their own (the
     * two objects' read scopes cover them).
     */
    public const PROBES = [
        'crm.objects.companies.read' => ['GET', '/crm/v3/objects/companies', ['limit' => '1', 'archived' => 'false']],
        'crm.objects.contacts.read'  => ['GET', '/crm/v3/objects/contacts', ['limit' => '1', 'archived' => 'false']],
        'crm.objects.owners.read'    => ['GET', '/crm/v3/owners', ['limit' => '1']],
        'crm.schemas.companies.read' => ['GET', '/crm/v3/properties/companies', []],
        'crm.schemas.contacts.read'  => ['GET', '/crm/v3/properties/contacts', []],
        'crm.lists.read'             => ['POST', '/crm/v3/lists/search', []],
        // 0.14.0: the catalogue (optional scopes, probed so a service key can offer them).
        'crm.objects.products.read'   => ['GET', '/crm/v3/objects/products', ['limit' => '1', 'archived' => 'false']],
        'crm.objects.line_items.read' => ['GET', '/crm/v3/objects/line_items', ['limit' => '1', 'archived' => 'false']],
        // 0.17.0 (T061): the teams (an optional read-only scope).
        'settings.users.teams.read' => ['GET', '/settings/v3/users/teams', []],
    ];

    /**
     * Most associated ids of one kind kept per engagement (0.12.0; audit ZDE-L1: 20, so a page locks and looks up at
     * most a few thousand records).
     */
    public const MAX_ASSOCIATED = 20;

    /** HubSpot's primary company association (contact ⇒ company, HUBSPOT_DEFINED). */
    private const PRIMARY_COMPANY = 1;

    /**
     * Wires the client: the kit's own ({@see HubSpotHttpClientFactory}) or, 0.18.0, the host's `import.hubspot.http_client`.
     * Either way every request carries the kit's own safety options ({@see self::call()}).
     *
     * @param int $timeout idle timeout in seconds (`import.hubspot.http.timeout`)
     * @param int $maxDuration seconds per request (`import.hubspot.http.max_duration`)
     */
    public function __construct(
        private HttpClientInterface $client,
        private int $maxResponseBytes = 8388608,
        private ?HubSpotRequestOptionsInterface $options = null,
        private int $timeout = 10,
        private int $maxDuration = 30,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function accountId(HubSpotToken $token): HubSpotAccountId
    {
        $data = $this->call($token, 'GET', '/account-info/v3/details');

        return $this->parseAccount($data['portalId'] ?? null);
    }

    /**
     * {@inheritDoc}
     */
    public function probe(HubSpotToken $token, string $scope): bool
    {
        [$method, $path, $query] = self::PROBES[$scope] ?? throw new HubSpotException(HubSpotException::BAD_RESPONSE);

        try {
            $this->call($token, $method, $path, $query, $method === 'POST' ? ['count' => 1, 'offset' => 0] : null);
        } catch (HubSpotException $e) {
            if ($e->errorCode === HubSpotException::SCOPE_MISSING) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function tokenInfo(HubSpotToken $token): HubSpotTokenInfo
    {
        try {
            $data = $this->call($token, 'POST', '/oauth/v2/private-apps/get/access-token-info', [], ['tokenKey' => $token->reveal()]);
        } catch (HubSpotException $e) {
            // HubSpot answers a credential it does not know here (a service key) with 400 / 404; nothing else means that.
            throw in_array($e->status, [400, 404], true) ? new HubSpotException(HubSpotException::UNKNOWN_TOKEN, $e->status) : $e;
        }
        $hub    = $data['hubId'] ?? null;
        $scopes = [];
        foreach (is_array($data['scopes'] ?? null) ? $data['scopes'] : [] as $scope) {
            // Fails closed (audit ZAM-3): an entry the kit cannot read, or one past the 200th, counts as a write scope.
            $scopes[] = is_string($scope) && preg_match('/\A[a-z0-9._-]{1,100}\z/D', $scope) === 1 && count($scopes) < 200 ? $scope : HubSpotTokenInfo::UNREADABLE;
        }

        return new HubSpotTokenInfo($this->parseAccount($hub), $scopes);
    }

    /**
     * {@inheritDoc}
     */
    public function count(HubSpotToken $token, HubSpotObject|HubSpotActivity|HubSpotCatalog $object): int
    {
        $data  = $this->call($token, 'POST', '/crm/v3/objects/' . rawurlencode($object->value) . '/search', [], ['limit' => 1, 'properties' => ['hs_object_id']]);
        $total = $data['total'] ?? null;

        return is_int($total) && $total >= 0 ? $total : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
    }

    /**
     * {@inheritDoc}
     */
    public function properties(HubSpotToken $token, HubSpotObject $object): array
    {
        $data       = $this->call($token, 'GET', '/crm/v3/properties/' . rawurlencode($object->value));
        $properties = [];
        foreach ($this->results($data) as $row) {
            $name = $row['name'] ?? null;
            // Sensitive and highly sensitive properties are never offered: reading one needs a
            // `.sensitive.read` / `.highly_sensitive.read` scope (HubSpot answers 403 without it), which H1 never asks for.
            $sensitivity = $row['dataSensitivity'] ?? 'non_sensitive';
            if (is_string($name) && HubSpotKey::isValid($name) && $sensitivity === 'non_sensitive' && count($properties) < 1000) {
                $properties[] = new HubSpotProperty(new HubSpotKey($name), $this->text($row['label'] ?? null, 255) ?? $name, $this->text($row['type'] ?? null, 40) ?? 'string');
            }
        }

        return $properties;
    }

    /**
     * {@inheritDoc}
     */
    public function records(HubSpotToken $token, HubSpotObject $object, array $properties, ?HubSpotCursor $after, int $limit): HubSpotPage
    {
        $names = array_map(static fn (HubSpotKey $k): string => $k->value, $properties);
        $query = ['limit' => (string) $limit, 'archived' => 'false'];
        if ($names !== []) {
            $query['properties'] = implode(',', $names);
        }
        if ($after instanceof HubSpotCursor) {
            $query['after'] = $after->value;
        }
        $data    = $this->call($token, 'GET', '/crm/v3/objects/' . rawurlencode($object->value), $query);
        $records = [];
        foreach ($this->results($data) as $row) {
            $records[] = new HubSpotRecord($this->objectId($row['id'] ?? null), $this->values($row, $names));
        }

        return new HubSpotPage($records, $this->next($data));
    }

    /**
     * {@inheritDoc}
     */
    public function engagements(HubSpotToken $token, HubSpotActivity $kind, ?HubSpotCursor $after, int $limit): HubSpotEngagementPage
    {
        $names = $kind->properties();
        $query = ['limit' => (string) $limit, 'archived' => 'false', 'properties' => implode(',', $names), 'associations' => 'contacts,companies'];
        if ($after instanceof HubSpotCursor) {
            $query['after'] = $after->value;
        }
        $data        = $this->call($token, 'GET', '/crm/v3/objects/' . rawurlencode($kind->value), $query);
        $engagements = [];
        foreach ($this->results($data) as $row) {
            $associations = is_array($row['associations'] ?? null) ? $row['associations'] : [];
            // 0.12.1 (audit ZDE-v-1): every inline contact id is kept for the erased-person check; only the records used
            // as subjects are capped.
            $contacts      = $this->associated($associations['contacts'] ?? null);
            $engagements[] = new HubSpotEngagement($this->objectId($row['id'] ?? null), $this->values($row, $names), array_slice($contacts, 0, self::MAX_ASSOCIATED), array_slice($this->associated($associations['companies'] ?? null), 0, self::MAX_ASSOCIATED), $contacts);
        }

        return new HubSpotEngagementPage($engagements, $this->next($data));
    }

    /**
     * {@inheritDoc}
     */
    public function currency(HubSpotToken $token): string
    {
        $currency = $this->call($token, 'GET', '/account-info/v3/details')['companyCurrency'] ?? null;

        return is_string($currency) && preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? $currency : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
    }

    /**
     * {@inheritDoc}
     */
    public function catalog(HubSpotToken $token, HubSpotCatalog $kind, ?HubSpotCursor $after, int $limit): HubSpotCatalogPage
    {
        $names = $kind->properties();
        $query = ['limit' => (string) $limit, 'archived' => 'false', 'properties' => implode(',', $names)];
        if ($kind === HubSpotCatalog::LineItem) {
            $query['associations'] = 'deals';
        }
        if ($after instanceof HubSpotCursor) {
            $query['after'] = $after->value;
        }
        $data  = $this->call($token, 'GET', '/crm/v3/objects/' . rawurlencode($kind->value), $query);
        $items = [];
        foreach ($this->results($data) as $row) {
            $associations = is_array($row['associations'] ?? null) ? $row['associations'] : [];
            $items[]      = new HubSpotCatalogItem($this->objectId($row['id'] ?? null), $this->values($row, $names), array_slice($this->associated($associations['deals'] ?? null), 0, self::MAX_ASSOCIATED));
        }

        return new HubSpotCatalogPage($items, $this->next($data));
    }

    /**
     * {@inheritDoc}
     */
    public function associations(HubSpotToken $token, array $contacts): array
    {
        if ($contacts === []) {
            return [];
        }
        $data         = $this->call($token, 'POST', '/crm/v4/associations/contacts/companies/batch/read', [], ['inputs' => array_map(static fn (HubSpotObjectId $id): array => ['id' => $id->value], array_slice($contacts, 0, 100))]);
        $associations = [];
        foreach ($this->results($data) as $row) {
            $from    = is_array($row['from'] ?? null) ? $row['from'] : [];
            $contact = $this->objectId($from['id'] ?? null);
            foreach (is_array($row['to'] ?? null) ? $row['to'] : [] as $to) {
                if (!is_array($to)) {
                    throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
                }
                $primary = false;
                foreach (is_array($to['associationTypes'] ?? null) ? $to['associationTypes'] : [] as $type) {
                    $primary = $primary || (is_array($type) && ($type['typeId'] ?? null) === self::PRIMARY_COMPANY && ($type['category'] ?? null) === 'HUBSPOT_DEFINED');
                }
                $associations[] = new HubSpotAssociation($contact, $this->objectId($to['toObjectId'] ?? null), $primary);
            }
        }

        return $associations;
    }

    /**
     * {@inheritDoc}
     */
    public function owners(HubSpotToken $token, ?HubSpotCursor $after, int $limit): HubSpotOwnerPage
    {
        $query = ['limit' => (string) $limit];
        if ($after instanceof HubSpotCursor) {
            $query['after'] = $after->value;
        }
        $data   = $this->call($token, 'GET', '/crm/v3/owners', $query);
        $owners = [];
        foreach ($this->results($data) as $row) {
            $email = $row['email'] ?? null;
            try {
                $address = is_string($email) ? new EmailAddress($email) : null;
            } catch (InvalidArgumentException) {
                $address = null;
            }
            $user     = $row['userId'] ?? null;
            $owners[] = new HubSpotOwner($this->objectId($row['id'] ?? null), $address, $user === null ? null : $this->objectId($user), $this->teamsOf($row['teams'] ?? null));
        }

        return new HubSpotOwnerPage($owners, $this->next($data));
    }

    /**
     * {@inheritDoc}
     */
    public function teams(HubSpotToken $token): array
    {
        $teams = [];
        foreach (array_slice($this->results($this->call($token, 'GET', '/settings/v3/users/teams')), 0, HubSpotTeam::MAX_TEAMS) as $row) {
            $users = [];
            foreach ([$row['userIds'] ?? [], $row['secondaryUserIds'] ?? []] as $ids) {
                foreach (is_array($ids) ? $ids : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200) as $id) {
                    $user                = $this->objectId($id);
                    $users[$user->value] = $user;
                }
            }
            $teams[] = new HubSpotTeam($this->objectId($row['id'] ?? null), $this->text($row['name'] ?? null, 120) ?? '', array_slice(array_values($users), 0, HubSpotTeam::MAX_USERS));
        }

        return $teams;
    }

    /**
     * {@inheritDoc}
     */
    public function lists(HubSpotToken $token, array $ids = []): array
    {
        $body = ['count' => 250, 'offset' => 0];
        if ($ids !== []) {
            $body['listIds'] = array_map(static fn (HubSpotObjectId $id): string => $id->value, $ids);
        }
        $data  = $this->call($token, 'POST', '/crm/v3/lists/search', [], $body);
        $lists = [];
        foreach (is_array($data['lists'] ?? null) ? $data['lists'] : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200) as $row) {
            if (!is_array($row)) {
                throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
            }
            $type       = $row['objectTypeId'] ?? null;
            $additional = is_array($row['additionalProperties'] ?? null) ? $row['additionalProperties'] : [];
            $size       = $row['size'] ?? $additional['hs_list_size'] ?? 0;
            $lists[]    = new HubSpotList($this->objectId($row['listId'] ?? null), $this->text($row['name'] ?? null, 255) ?? '', is_string($type) ? (self::LIST_OBJECTS[$type] ?? null) : null, is_numeric($size) ? (int) $size : 0);
        }

        return $lists;
    }

    /**
     * {@inheritDoc}
     */
    public function members(HubSpotToken $token, HubSpotObjectId $list, ?HubSpotCursor $after, int $limit): HubSpotIdPage
    {
        $query = ['limit' => (string) $limit];
        if ($after instanceof HubSpotCursor) {
            $query['after'] = $after->value;
        }
        $data = $this->call($token, 'GET', '/crm/v3/lists/' . rawurlencode($list->value) . '/memberships', $query);
        $ids  = [];
        foreach ($this->results($data) as $row) {
            $ids[] = $this->objectId($row['recordId'] ?? null);
        }

        return new HubSpotIdPage($ids, $this->next($data));
    }

    /**
     * An owner's `teams: [{id, name, primary}]` (0.17.0; absent: none).
     *
     * @throws HubSpotException
     *
     * @return list<HubSpotTeam>
     */
    private function teamsOf(mixed $block): array
    {
        if ($block === null) {
            return [];
        }
        $teams = [];
        // A block that is not a list is read as one bad entry.
        foreach (is_array($block) ? $block : [$block] as $team) {
            if (!is_array($team)) {
                throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
            }
            $teams[] = new HubSpotTeam($this->objectId($team['id'] ?? null), $this->text($team['name'] ?? null, 120) ?? '', [], ($team['primary'] ?? false) === true);
        }

        return array_slice($teams, 0, HubSpotTeam::MAX_TEAMS);
    }

    /**
     * The requested properties of a result row as strings (null: no value).
     *
     * @param array<array-key, mixed> $row
     * @param list<string> $names
     *
     * @return array<string, string|null>
     */
    private function values(array $row, array $names): array
    {
        $values = [];
        $raw    = is_array($row['properties'] ?? null) ? $row['properties'] : [];
        foreach ($names as $name) {
            $value         = $raw[$name] ?? null;
            $values[$name] = is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : (is_bool($value) ? ($value ? 'true' : 'false') : null));
        }

        return $values;
    }

    /**
     * The distinct ids of one association kind of a v3 result (`{"results": [{"id": …, "type": …}]}`), every inline one
     * (the caller caps the ones it uses, {@see self::MAX_ASSOCIATED}); the association's own paging is not followed.
     *
     * @throws HubSpotException
     *
     * @return list<HubSpotObjectId>
     */
    private function associated(mixed $block): array
    {
        if ($block === null) {
            return [];
        }
        $rows = is_array($block) && is_array($block['results'] ?? null) ? $block['results'] : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
        $ids  = [];
        foreach ($rows as $row) {
            $id              = $this->objectId(is_array($row) ? ($row['id'] ?? null) : null);
            $ids[$id->value] = $id;
        }

        return array_values($ids);
    }

    /**
     * One request to the constant host: the decoded JSON object. 0.18.0: the safety options are set on the request
     * itself, so a host client (`import.hubspot.http_client`) cannot loosen them with its defaults: the absolute URL
     * (a host `base_uri` is ignored), no redirects, both deadlines, peer and host checks on, no host credential (the
     * token is the only `Authorization`), and the body cap while streaming. The OutboundUrlGuard pin still applies.
     *
     * @param array<string, string> $query
     * @param array<string, mixed>|null $json
     *
     * @throws HubSpotException
     *
     * @return array<array-key, mixed>
     */
    private function call(HubSpotToken $token, string $method, string $path, array $query = [], ?array $json = null): array
    {
        $url     = self::BASE_URL . $path;
        $options = [
            'headers'       => ['Authorization' => 'Bearer ' . $token->reveal(), 'Accept' => 'application/json', 'User-Agent' => 'nowo-crm-kit'],
            'auth_basic'    => null,
            'auth_bearer'   => null,
            'max_redirects' => 0,
            'timeout'       => $this->timeout,
            'max_duration'  => $this->maxDuration,
            'verify_peer'   => true,
            'verify_host'   => true,
            'buffer'        => false,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }
        $resolve = $this->options?->options($url)['resolve'] ?? null;
        if (is_array($resolve)) {
            $options['resolve'] = $resolve;
        }

        $status = 0;

        try {
            $response = $this->client->request($method, $url, $options);
            $status   = $response->getStatusCode();
            $body     = '';
            foreach ($this->client->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > $this->maxResponseBytes) {
                    $response->cancel();

                    throw new HubSpotException(HubSpotException::BAD_RESPONSE, $status);
                }
            }
            if ($status < 200 || $status >= 300) {
                $headers = $response->getHeaders(false);

                throw $this->refusal($status, $headers['retry-after'][0] ?? null, $body);
            }
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (TransportExceptionInterface) {
            throw new HubSpotException(HubSpotException::UNAVAILABLE);
        } catch (JsonException) {
            throw new HubSpotException(HubSpotException::BAD_RESPONSE, $status);
        }

        return is_array($data) ? $data : throw new HubSpotException(HubSpotException::BAD_RESPONSE, $status);
    }

    /**
     * The failure of a non-2xx answer (its body is read only for the daily-limit policy name).
     */
    private function refusal(int $status, ?string $retryAfter, string $body): HubSpotException
    {
        return match (true) {
            $status === 401                 => new HubSpotException(HubSpotException::TOKEN_INVALID, $status),
            $status === 403                 => new HubSpotException(HubSpotException::SCOPE_MISSING, $status),
            $status === 429                 => new HubSpotException(HubSpotException::RATE_LIMITED, $status, $retryAfter !== null && preg_match('/\A[0-9]{1,5}\z/D', trim($retryAfter)) === 1 ? (int) trim($retryAfter) : null, preg_match('/"policyName"\s*:\s*"DAILY"/', $body) === 1),
            $status >= 500 && $status < 600 => new HubSpotException(HubSpotException::UNAVAILABLE, $status),
            default                         => new HubSpotException(HubSpotException::BAD_RESPONSE, $status),
        };
    }

    /**
     * The `results` array of objects.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws HubSpotException
     *
     * @return list<array<array-key, mixed>>
     */
    private function results(array $data): array
    {
        $results = $data['results'] ?? null;
        if (!is_array($results)) {
            throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
        }
        $rows = [];
        foreach ($results as $row) {
            $rows[] = is_array($row) ? $row : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
        }

        return $rows;
    }

    /**
     * The next page's `after` token (never the `link`).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws HubSpotException
     */
    private function next(array $data): ?HubSpotCursor
    {
        $paging = is_array($data['paging'] ?? null) ? $data['paging'] : [];
        $next   = is_array($paging['next'] ?? null) ? $paging['next'] : [];
        $after  = $next['after'] ?? null;
        if ($after === null) {
            return null;
        }

        return is_string($after) && HubSpotCursor::isValid($after) ? new HubSpotCursor($after) : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
    }

    /**
     * A numeric HubSpot id given as a string or an integer.
     *
     * @throws HubSpotException
     */
    private function objectId(mixed $value): HubSpotObjectId
    {
        $id = is_int($value) ? (string) $value : $value;

        return is_string($id) && HubSpotObjectId::isValid($id) ? new HubSpotObjectId($id) : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
    }

    /**
     * An account id (token info `hubId`, account info `portalId`).
     *
     * @throws HubSpotException
     */
    private function parseAccount(mixed $value): HubSpotAccountId
    {
        $id = is_int($value) ? (string) $value : $value;

        return is_string($id) && HubSpotAccountId::isValid($id) ? new HubSpotAccountId($id) : throw new HubSpotException(HubSpotException::BAD_RESPONSE, 200);
    }

    /**
     * A label or a type: valid UTF-8, control and format characters removed, at most `$max` characters; null when
     * empty or not text.
     */
    private function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            return null;
        }
        $clean = trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }
}
