<?php

namespace Egulias\EmailValidator\Tests\EmailValidator\Validation;

use Egulias\EmailValidator\EmailLexer;
use Egulias\EmailValidator\Result\InvalidEmail;
use Egulias\EmailValidator\Result\Reason\DomainAcceptsNoMail;
use Egulias\EmailValidator\Result\Reason\LocalOrReservedDomain;
use Egulias\EmailValidator\Result\Reason\NoDNSRecord;
use Egulias\EmailValidator\Result\Reason\UnableToGetDNSRecord;
use Egulias\EmailValidator\Validation\DNSCheckValidation;
use Egulias\EmailValidator\Validation\DNSGetRecordWrapper;
use Egulias\EmailValidator\Validation\DNSRecords;
use Egulias\EmailValidator\Warning\NoDNSMXRecord;
use PHPUnit\Framework\TestCase;

class DNSCheckValidationTest extends TestCase
{
    public static function validEmailsProvider()
    {
        return [
            // dot-atom
            ['Abc@ietf.org'],
            ['Abc@fake.ietf.org'],
            ['ABC@ietf.org'],
            ['Abc.123@ietf.org'],
            ['user+mailbox/department=shipping@ietf.org'],
            ['!#$%&\'*+-/=?^_`.{|}~@ietf.org'],

            // quoted string
            ['"Abc@def"@ietf.org'],
            ['"Fred\ Bloggs"@ietf.org'],
            ['"Joe.\\Blow"@ietf.org'],

            // unicode
            ['info@ñandu.cl'],
            ['ñandu@ñandu.cl'],
        ];
    }

    public static function localOrReservedEmailsProvider()
    {
        return [
            // Reserved Top Level DNS Names
            ['test'],
            ['example'],
            ['invalid'],
            ['localhost'],

            // mDNS
            ['local'],

            // Private DNS Namespaces
            ['intranet'],
            ['internal'],
            ['private'],
            ['corp'],
            ['home'],
            ['lan'],
        ];
    }

    /**
     * @dataProvider validEmailsProvider
     */
    public function testValidDNS($validEmail)
    {
        $validation = new DNSCheckValidation();
        $this->assertTrue($validation->isValid($validEmail, new EmailLexer()));
    }

    public function testInvalidDNS()
    {
        $validation = new DNSCheckValidation();
        $this->assertFalse($validation->isValid("example@invalid.example.com", new EmailLexer()));
    }

    /**
     * @dataProvider localOrReservedEmailsProvider
     */
    public function testLocalOrReservedDomainError($localOrReservedEmails)
    {
        $validation = new DNSCheckValidation();
        $expectedError = new InvalidEmail(new LocalOrReservedDomain(), $localOrReservedEmails);
        $validation->isValid($localOrReservedEmails, new EmailLexer());
        $this->assertEquals($expectedError, $validation->getError());
    }

    public function testDomainAcceptsNoMailError()
    {
        $validation = new DNSCheckValidation();
        $expectedError = new InvalidEmail(new DomainAcceptsNoMail(), "");
        $isValidResult = $validation->isValid("nullmx@example.com", new EmailLexer());
        $this->assertEquals($expectedError, $validation->getError());
        $this->assertFalse($isValidResult);
    }

    public function testDNSWarnings()
    {
        $this->markTestSkipped('Need to found a domain with AAAA records and no MX that fails later in the validations');
        $validation = new DNSCheckValidation();
        $expectedWarnings = [NoDNSMXRecord::CODE => new NoDNSMXRecord()];
        $validation->isValid("example@invalid.example.com", new EmailLexer());
        $this->assertEquals($expectedWarnings, $validation->getWarnings());
    }

    public function testNoDNSError()
    {
        $validation = new DNSCheckValidation();
        $expectedError = new InvalidEmail(new NoDNSRecord(), '');
        $validation->isValid("example@invalid.example.com", new EmailLexer());
        $this->assertEquals($expectedError, $validation->getError());
    }

    /**
     * @group flaky
     */
    public function testUnableToGetDNSRecord()
    {
        error_reporting(\E_ALL);

        // UnableToGetDNSRecord raises on network errors (e.g. timeout) that we can‘t emulate in tests (for sure),
        // but we can simulate with the wrapper helper

        $wrapper = new class extends DNSGetRecordWrapper {
            public function getRecords(string $host, int $type) : DNSRecords
            {
                return new DNSRecords([], true);
            }
        };

        $validation = new DNSCheckValidation($wrapper);
        $expectedError = new InvalidEmail(new UnableToGetDNSRecord(), '');

        $validation->isValid('example@invalid.example.com', new EmailLexer());
        $this->assertEquals($expectedError, $validation->getError());
    }

    public function testMissingTypeKey()
    {
        $wrapper = new class extends DNSGetRecordWrapper {
            public function getRecords(string $host, int $type): DNSRecords
            {
                return new DNSRecords(['host' => 'test']);
            }
        };

        $validation = new DNSCheckValidation($wrapper);
        $expectedError = new InvalidEmail(new NoDNSRecord(), '');

        $validation->isValid('example@invalid.example.com', new EmailLexer());
        $this->assertEquals($expectedError, $validation->getError());
    }

    /**
     * @param array<string, list<array<string, mixed>>> $zone records by host
     * @param list<string> $queried filled with every host that was looked up
     */
    private static function zoneWrapper(array $zone, array &$queried = []): DNSGetRecordWrapper
    {
        return new class ($zone, $queried) extends DNSGetRecordWrapper {
            private $queried;

            public function __construct(private array $zone, array &$queried)
            {
                $this->queried = &$queried;
            }

            public function getRecords(string $host, int $type): DNSRecords
            {
                $this->queried[] = $host;
                $wanted = $type === DNS_AAAA ? ['AAAA'] : ['A', 'MX'];

                return new DNSRecords(array_values(array_filter(
                    $this->zone[$host] ?? [],
                    static fn (array $record): bool => in_array($record['type'], $wanted, true)
                )));
            }
        };
    }

    public function testNullMxOnRecipientDomainIsNotOverriddenByParentMx()
    {
        $validation = new DNSCheckValidation(self::zoneWrapper([
            'example.org' => [['host' => 'example.org', 'type' => 'MX', 'pri' => 10, 'target' => 'mx.example.org']],
            'team.example.org' => [['host' => 'team.example.org', 'type' => 'MX', 'pri' => 0, 'target' => '']],
        ]));

        $this->assertFalse($validation->isValid('user@team.example.org', new EmailLexer()));
        $this->assertEquals(new InvalidEmail(new DomainAcceptsNoMail(), ''), $validation->getError());
    }

    public function testRecipientDomainRecordsAreCheckedBeforeItsParents()
    {
        $queried = [];
        $validation = new DNSCheckValidation(self::zoneWrapper([
            'team.example.org' => [['host' => 'team.example.org', 'type' => 'MX', 'pri' => 10, 'target' => 'mx.example.org']],
        ], $queried));

        $this->assertTrue($validation->isValid('user@team.example.org', new EmailLexer()));
        $this->assertSame(['team.example.org'], array_values(array_unique($queried)));
    }

    public function testRecipientDomainWithOnlyAaaaRecordIsValid()
    {
        $validation = new DNSCheckValidation(self::zoneWrapper([
            'team.example.org' => [['host' => 'team.example.org', 'type' => 'AAAA', 'ipv6' => '2001:db8::1']],
        ]));

        $this->assertTrue($validation->isValid('user@team.example.org', new EmailLexer()));
        $this->assertNull($validation->getError());
    }

    public function testParentIsStillConsultedWhenRecipientDomainHasNoRecords()
    {
        // Behaviour from #355 (see 'Abc@fake.ietf.org' above), kept as is.
        $validation = new DNSCheckValidation(self::zoneWrapper([
            'example.org' => [['host' => 'example.org', 'type' => 'MX', 'pri' => 10, 'target' => 'mx.example.org']],
        ]));

        $this->assertTrue($validation->isValid('user@team.example.org', new EmailLexer()));
        $this->assertNull($validation->getError());
    }

    public function testErrorDescribesRecipientDomainWhenParentAlsoFails()
    {
        $validation = new DNSCheckValidation(self::zoneWrapper([
            'example.org' => [['host' => 'example.org', 'type' => 'MX', 'pri' => 0, 'target' => '']],
        ]));

        $this->assertFalse($validation->isValid('user@team.example.org', new EmailLexer()));
        $this->assertEquals(new InvalidEmail(new NoDNSRecord(), ''), $validation->getError());
    }
}
