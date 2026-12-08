<?php
namespace iMSCP\Plugin\SGW_GraphQL\Test\Integration;

/**
 * i-MSCP SGW_GraphQL plugin
 * Copyright (C) 2026 Cambell Prince <cambell.prince@gmail.com>
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA  02110-1301, USA.
 */

use GraphQL\Error\DebugFlag;
use GraphQL\Executor\Promise\Adapter\SyncPromise;
use GraphQL\GraphQL;
use iMSCP\Plugin\SGW_GraphQL\Api\Container;
use iMSCP\Plugin\SGW_GraphQL\Repository\Db;
use iMSCP\Plugin\SGW_GraphQL\Resolver\QueryResolver;
use iMSCP\Plugin\SGW_GraphQL\Support\ApiException;
use iMSCP\Plugin\SGW_GraphQL\Support\ErrorCode;
use iMSCP\Plugin\SGW_GraphQL\Support\GlobalId;
use iMSCP\Plugin\SGW_GraphQL\Support\NodeType;

class QueryResolverTest extends IntegrationTestCase
{
    /** @var Db */
    private $db;

    /** @var Fixture */
    private $fixture;

    /** @var QueryResolver */
    private $resolver;

    /** @var Container */
    private $container;

    protected function setUp(): void
    {
        $this->db = Db::fromPanel();
        $this->fixture = new Fixture($this->db);
        $this->fixture->seed();

        // Built through the container, not by hand: this test is as much
        // about the wiring as about the six fields.
        $container = Container::forTesting(
            dirname(__DIR__, 2),
            array(),
            static function (string $sql, array $bind = array()) { return null; },
            static function (int $adminId) { return null; },
            static function (int $adminId) { return true; },
            $this->db
        );
        $this->container = $container;
        $maps = $container->resolverMaps();
        $this->resolver = $this->queryResolverOf($maps);
    }

    /**
     * The container hands back maps, not resolvers; the bound object of any
     * Query.* entry is the QueryResolver that owns it.
     *
     * @param array<string, array<string, callable>> $maps
     */
    private function queryResolverOf(array $maps): QueryResolver
    {
        $entry = $maps['QueryResolver']['Query.node'];

        return $entry[0];
    }

    protected function tearDown(): void
    {
        $this->fixture->rollBack();
    }

    private function context(string $who): array
    {
        return array('identity' => $this->fixture->identity($who));
    }

    private function info(): \GraphQL\Type\Definition\ResolveInfo
    {
        return $this->createMock(\GraphQL\Type\Definition\ResolveInfo::class);
    }

    private function value($deferred)
    {
        SyncPromise::runQueue();

        return $deferred->result;
    }

    public function testNodeFindsEveryKindTheCallerOwns(): void
    {
        $cases = array(
            NodeType::CUSTOMER       => $this->fixture->customerId(),
            NodeType::DOMAIN         => $this->fixture->domainId(),
            NodeType::SUBDOMAIN      => $this->fixture->subdomainId(),
            NodeType::DOMAIN_ALIAS   => $this->fixture->aliasId(),
            NodeType::MAIL_ACCOUNT   => $this->fixture->mailboxId(),
            NodeType::SQL_DATABASE   => $this->fixture->sqlDatabaseId(),
            NodeType::SQL_USER       => $this->fixture->sqlUserId(),
            NodeType::DNS_RECORD     => $this->fixture->dnsRecordId()
        );

        foreach ($cases as $tag => $id) {
            $node = $this->value($this->resolver->resolveNode(
                null, array('id' => GlobalId::encode($tag, $id)),
                $this->context('customer'), $this->info()
            ));

            self::assertNotNull($node, $tag);
            self::assertSame($tag, $node['__tag'], $tag);
        }
    }

    public function testNodeFindsAStringKeyedFtpUser(): void
    {
        $node = $this->value($this->resolver->resolveNode(
            null,
            array('id' => GlobalId::encodeKey(
                NodeType::FTP_USER, $this->fixture->ftpUserId()
            )),
            $this->context('customer'), $this->info()
        ));

        self::assertSame($this->fixture->ftpUserId(), $node['username']);
    }

    public function testAnAliasSubdomainIsFoundByItsOwnTag(): void
    {
        // Decision D1 end to end: the identifier says AliasSubdomain and the
        // object says its __typename is Subdomain.
        $node = $this->value($this->resolver->resolveNode(
            null,
            array('id' => GlobalId::encode(
                NodeType::ALIAS_SUBDOMAIN, $this->fixture->aliasSubdomainId()
            )),
            $this->context('customer'), $this->info()
        ));

        self::assertSame(NodeType::ALIAS_SUBDOMAIN, $node['__tag']);
        self::assertSame('blog.' . $this->fixture->aliasName(), $node['name']);
    }

    public function testAStrangersObjectIsNotFoundRatherThanForbidden(): void
    {
        // Spec section 6.3. FORBIDDEN would confirm the object exists, which
        // is exactly the disclosure NOT_FOUND is chosen to avoid.
        try {
            $this->resolver->resolveNode(
                null,
                array('id' => GlobalId::encode(
                    NodeType::DOMAIN, $this->fixture->domainId()
                )),
                $this->context('otherCustomer'), $this->info()
            );
            self::fail('a stranger must not reach this domain');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::NOT_FOUND, $e->getErrorCode());
        }
    }

    public function testAMalformedIdentifierIsAlsoNotFound(): void
    {
        // A third answer here - BAD_USER_INPUT - would let a caller tell a
        // well-formed unreachable id from a malformed one, and then probe.
        //
        // The last three are the shapes decodeKey() accepts and getId() does
        // not: every type but FtpUser has an integer key, and a non-integer
        // key for one of them reached OwnershipResolver::bindValue() as an
        // uncaught InvalidArgumentException - an INTERNAL with a correlation
        // id, which is the third answer this test exists to rule out.
        $ids = array(
            '', 'not-base64', GlobalId::encode('Htaccess', 1),
            GlobalId::encodeKey(NodeType::DOMAIN, 'abc'),
            GlobalId::encodeKey(NodeType::DOMAIN, '0'),
            GlobalId::encodeKey(NodeType::CUSTOMER, '03')
        );

        foreach ($ids as $id) {
            try {
                $this->resolver->resolveNode(
                    null, array('id' => $id), $this->context('customer'), $this->info()
                );
                self::fail('a malformed identifier must be NOT_FOUND: ' . $id);
            } catch (ApiException $e) {
                self::assertSame(ErrorCode::NOT_FOUND, $e->getErrorCode(), $id);
            }
        }
    }

    public function testADisabledCustomerReportsAndFiltersAsDisabled(): void
    {
        // customerSetState leaves admin_status at ok and writes the state to
        // domain_status. The customer must report DISABLED, and a state
        // filter must agree with what each customer reports.
        $statement = $this->db->pdo()->prepare(
            "UPDATE domain SET domain_status = 'disabled' WHERE domain_id = ?"
        );
        $statement->execute(array($this->fixture->siblingDomainId()));

        $byState = function (string $state): array {
            $response = $this->execute(
                '{ customers(filter: { state: ' . $state . ' }) { nodes { username provisioning { state } } } }'
            );
            self::assertArrayNotHasKey(
                'errors', $response, json_encode($response['errors'] ?? array())
            );
            $states = array();
            foreach ($response['data']['customers']['nodes'] as $node) {
                $states[$node['username']] = $node['provisioning']['state'];
            }

            return $states;
        };

        $disabled = $byState('DISABLED');
        self::assertSame('DISABLED', $disabled[Fixture::PREFIX . 'sibling'] ?? null);
        self::assertArrayNotHasKey(Fixture::PREFIX . 'customer', $disabled);

        $ok = $byState('OK');
        self::assertArrayNotHasKey(Fixture::PREFIX . 'sibling', $ok);
        self::assertSame('OK', $ok[Fixture::PREFIX . 'customer'] ?? null);
    }

    public function testAnAccountWithNoResellerDoesNotNullThePageAroundIt(): void
    {
        // admin.created_by is nullable, and an account whose creator is not a
        // reseller has no Reseller to answer with. While the field was
        // Reseller! that null nulled the whole Customer, and inside
        // CustomerConnection.nodes: [Customer!]! it nulled the connection - so
        // one such row broke Query.customers for every customer in the page.
        $statement = $this->db->pdo()->prepare(
            'UPDATE admin SET created_by = NULL WHERE admin_id = ?'
        );
        $statement->execute(array($this->fixture->siblingId()));

        $response = $this->execute(
            '{ customers { nodes { username reseller { username } } } }'
        );

        self::assertArrayNotHasKey(
            'errors', $response, json_encode($response['errors'] ?? array())
        );

        $byName = array();

        foreach ($response['data']['customers']['nodes'] as $node) {
            $byName[$node['username']] = $node;
        }

        self::assertArrayHasKey(Fixture::PREFIX . 'sibling', $byName);
        self::assertNull($byName[Fixture::PREFIX . 'sibling']['reseller']);
        // The customer beside it in the same page still answers, which is the
        // half of this that was broken.
        self::assertSame(
            Fixture::PREFIX . 'reseller',
            $byName[Fixture::PREFIX . 'customer']['reseller']['username']
        );
    }

    /**
     * One document, executed against the real schema as the administrator.
     *
     * Through the executor rather than through the resolver, because what is
     * being asserted is what a non-null field does to the page around it -
     * which only the executor does.
     *
     * @return array<string, mixed>
     */
    private function execute(string $document): array
    {
        $result = GraphQL::executeQuery(
            $this->container->schemaFactory()->create(),
            $document,
            null,
            $this->context('admin')
        );

        return $result->toArray(DebugFlag::INCLUDE_DEBUG_MESSAGE);
    }

    public function testACustomerMayReadTheIdentityOfTheirOwnReseller(): void
    {
        // The SDL says so in as many words, and spec section 7.5 makes
        // Customer.reseller a non-null Reseller!, so the object is reachable
        // through the edge whatever Query.reseller answers. It answered
        // NOT_FOUND, which made the two disagree about the same object.
        $reseller = $this->value($this->resolver->resolveReseller(
            null,
            array('id' => GlobalId::encode(
                NodeType::RESELLER, $this->fixture->resellerId()
            )),
            $this->context('customer'), $this->info()
        ));

        self::assertNotNull($reseller);
        self::assertSame(Fixture::PREFIX . 'reseller', $reseller['username']);
        // "And nothing else" is ResellerResolver::requireReseller()'s job, and
        // ResellerResolverTest holds that half of the rule.
        self::assertNotNull($reseller['contact']['email']);
    }

    public function testACustomerMayNotReadAnotherReseller(): void
    {
        try {
            $this->resolver->resolveReseller(
                null,
                array('id' => GlobalId::encode(
                    NodeType::RESELLER, $this->fixture->otherResellerId()
                )),
                $this->context('customer'), $this->info()
            );
            self::fail('a customer must not reach another reseller');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::NOT_FOUND, $e->getErrorCode());
        }
    }

    public function testACustomerStillMayNotReadAHostingPlan(): void
    {
        // Their reseller's catalogue is the reseller's own property, and
        // admitting the customer to the reseller must not admit them to it.
        try {
            $this->resolver->resolveNode(
                null,
                array('id' => GlobalId::encode(
                    NodeType::HOSTING_PLAN, $this->fixture->hostingPlanId()
                )),
                $this->context('customer'), $this->info()
            );
            self::fail('a customer must not reach a hosting plan');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::NOT_FOUND, $e->getErrorCode());
        }
    }

    public function testACustomerListingCustomersSeesOnlyThemselves(): void
    {
        $connection = $this->value($this->resolver->resolveCustomers(
            null, array(), $this->context('customer'), $this->info()
        ));

        self::assertSame(1, $connection['totalCount']);
        self::assertSame(
            GlobalId::encode(NodeType::CUSTOMER, $this->fixture->customerId()),
            $connection['nodes'][0]['id']
        );
    }

    public function testAResellerListingCustomersSeesTheirOwnTwo(): void
    {
        $connection = $this->value($this->resolver->resolveCustomers(
            null, array(), $this->context('reseller'), $this->info()
        ));

        self::assertSame(2, $connection['totalCount']);
    }

    public function testAResellersCustomerListIgnoresAResellerIdFilter(): void
    {
        // Documented behaviour: "Administrators only; ignored for a reseller,
        // who only ever sees their own." Honouring it would let a reseller
        // read another reseller's customer list.
        $connection = $this->value($this->resolver->resolveCustomers(
            null,
            array('filter' => array('resellerId' => GlobalId::encode(
                NodeType::RESELLER, $this->fixture->otherResellerId()
            ))),
            $this->context('reseller'), $this->info()
        ));

        self::assertSame(2, $connection['totalCount']);
    }

    /**
     * Query.customers with a CustomerFilter, keyed by admin_id.
     *
     * @param array<string, mixed> $filter
     * @return int[]
     */
    private function customerIdsMatching(string $who, array $filter): array
    {
        $connection = $this->value($this->resolver->resolveCustomers(
            null, array('filter' => $filter), $this->context($who), $this->info()
        ));
        $ids = array();

        foreach ($connection['nodes'] as $node) {
            $ids[] = GlobalId::decode($node['id'])->getId();
        }

        self::assertSame($connection['totalCount'], count($ids));

        return $ids;
    }

    public function testDomainNameContainsFindsAPartOfTheDomainNameInAnyCase(): void
    {
        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'TSIBLING.t'))
        );
    }

    public function testDomainNameContainsFindsNobodyWhenNothingMatches(): void
    {
        self::assertSame(
            array(),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'sgwtnobody'))
        );
    }

    public function testDomainNameContainsTakesPercentAndUnderscoreLiterally(): void
    {
        // Unescaped, each of these would match a fixture domain.
        foreach (array('sgwt_ibling', 'sgwt%.test') as $fragment) {
            self::assertSame(
                array(),
                $this->customerIdsMatching('admin', array('domainNameContains' => $fragment)),
                $fragment
            );
        }

        $this->db->execute(
            'UPDATE domain SET domain_name = ? WHERE domain_id = ?',
            array('sgwt_100%.test', $this->fixture->siblingDomainId())
        );

        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 't_100%.'))
        );
    }

    public function testDomainNameContainsConvertsAUnicodeFragmentToTheStoredPunycode(): void
    {
        // i-MSCP stores sgwtmüller.test as its punycode.
        $this->db->execute(
            'UPDATE domain SET domain_name = ? WHERE domain_id = ?',
            array('xn--sgwtmller-u9a.test', $this->fixture->siblingDomainId())
        );

        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'SGWTMÜLLER'))
        );
        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'xn--sgwtm'))
        );
        // Documented: a punycode label is opaque, so part of a Unicode label
        // does not match.
        self::assertSame(
            array(),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'sgwtmüll'))
        );
    }

    public function testDomainNameContainsEncodesAsThePanelDoesAndKeepsItsDots(): void
    {
        // encode_idna() is non-transitional: straße is not strasse.
        $this->db->execute(
            'UPDATE domain SET domain_name = ? WHERE domain_id = ?',
            array('xn--sgwtstrae-n1a.test', $this->fixture->siblingDomainId())
        );

        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'sgwtstraße'))
        );
        // Each label is encoded on its own, so the trailing dot stays.
        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'sgwtstraße.'))
        );
        self::assertSame(
            array(),
            $this->customerIdsMatching('admin', array('domainNameContains' => '.sgwtstraße'))
        );
    }

    public function testTheExactDomainNameAcceptsUnicode(): void
    {
        $this->db->execute(
            'UPDATE domain SET domain_name = ? WHERE domain_id = ?',
            array('xn--sgwtmller-u9a.test', $this->fixture->siblingDomainId())
        );

        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainName' => 'sgwtmüller.test'))
        );
        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('domainName' => 'xn--sgwtmller-u9a.test'))
        );
        self::assertSame(
            array(),
            $this->customerIdsMatching('admin', array('domainName' => 'sgwtmüller'))
        );
    }

    public function testACustomersUsernameMatchesAUnicodeFragmentOfItsPunycode(): void
    {
        // A customer the panel created is named after its punycode domain.
        $this->db->execute(
            'UPDATE admin SET admin_name = ? WHERE admin_id = ?',
            array('xn--sgwtmller-u9a.test', $this->fixture->siblingId())
        );

        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('username' => 'sgwtmüller'))
        );
        self::assertSame(
            array($this->fixture->siblingId()),
            $this->customerIdsMatching('admin', array('username' => 'mller-u9a'))
        );
    }

    public function testDomainNameContainsKeepsAResellerToItsOwnCustomers(): void
    {
        $ids = $this->customerIdsMatching('reseller', array('domainNameContains' => 'sgwt'));
        sort($ids);
        $expected = array($this->fixture->customerId(), $this->fixture->siblingId());
        sort($expected);

        self::assertSame($expected, $ids);
        self::assertSame(
            array(),
            $this->customerIdsMatching('reseller', array('domainNameContains' => 'stranger'))
        );
        // The administrator does see the stranger, so the empty list above is
        // the reseller rule and not a fragment that matches nothing.
        self::assertSame(
            array($this->fixture->otherCustomerId()),
            $this->customerIdsMatching('admin', array('domainNameContains' => 'sgwtstranger'))
        );
    }

    public function testACustomerListingResellersSeesNone(): void
    {
        $connection = $this->value($this->resolver->resolveResellers(
            null, array(), $this->context('customer'), $this->info()
        ));

        self::assertSame(0, $connection['totalCount']);
        self::assertSame(array(), $connection['nodes']);
    }

    public function testAResellerListingResellersSeesOnlyThemselves(): void
    {
        $connection = $this->value($this->resolver->resolveResellers(
            null, array(), $this->context('reseller'), $this->info()
        ));

        self::assertSame(1, $connection['totalCount']);
        self::assertSame('sgwtreseller', $connection['nodes'][0]['username']);
    }

    public function testAnAdministratorListsEveryIpAddressTheServerHas(): void
    {
        $addresses = $this->value($this->resolver->resolveIpAddresses(
            null, array(), $this->context('admin'), $this->info()
        ));

        $numbers = array();

        foreach ($addresses as $address) {
            $numbers[] = $address['address'];
        }

        // The fixture's own IP, TEST-NET-3 and never routable, is enough to
        // prove this reached server_ips rather than a reseller's subset of
        // it - the box's other addresses may or may not be there too.
        self::assertContains('203.0.113.7', $numbers);
    }

    public function testAResellerMayNotListEveryIpAddressTheServerHas(): void
    {
        // A reseller reads its own addresses through Reseller.ipAddresses
        // (ACCOUNT_READ, see QueryResolver::scopeFor()), but the pool itself
        // belongs to the administrator, not to any one reseller.
        try {
            $this->resolver->resolveIpAddresses(
                null, array(), $this->context('reseller'), $this->info()
            );
            self::fail('a reseller must not list every IP address the server has');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::FORBIDDEN, $e->getErrorCode());
        }
    }

    public function testACustomerMayNotListEveryIpAddressTheServerHas(): void
    {
        try {
            $this->resolver->resolveIpAddresses(
                null, array(), $this->context('customer'), $this->info()
            );
            self::fail('a customer must not list every IP address the server has');
        } catch (ApiException $e) {
            self::assertSame(ErrorCode::FORBIDDEN, $e->getErrorCode());
        }
    }

    public function testPendingReturnsTheOneUnsettledObjectTheCustomerOwns(): void
    {
        // The fixture writes exactly one: the alias subdomain, status 'toadd'.
        // Anything else appearing here means pendingFor() is reaching outside
        // the customer.
        $pending = $this->value($this->resolver->resolvePending(
            null, array(), $this->context('customer'), $this->info()
        ));

        self::assertCount(1, $pending);
        self::assertSame(NodeType::ALIAS_SUBDOMAIN, $pending[0]['__tag']);
        self::assertSame('PENDING', $pending[0]['provisioning']['state']);
    }

    public function testAStrangerHasNothingPending(): void
    {
        $pending = $this->value($this->resolver->resolvePending(
            null, array(), $this->context('otherCustomer'), $this->info()
        ));

        self::assertSame(array(), $pending);
    }
}
