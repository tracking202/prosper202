<?php

declare(strict_types=1);

namespace Tests\Audit;

use PHPUnit\Framework\TestCase;
use Prosper202\Audit\AuditRecord;
use Prosper202\Audit\AuditTables;

final class AuditRecordTest extends TestCase
{
    /** @return iterable<string, array{array<int, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'an entity nobody listed' => [['passwords', 1, 'update'], 'not an entity'];
        yield 'a sentence for an action' => [['users', 1, 'set password to x'], 'action'];
        yield 'a person for an id' => [['users', 'ann@example.com', 'update'], 'entity id'];
        yield 'a value for a field' => [['users', 1, 'update', ['user_pass=hunter2']], 'field names'];
        yield 'a detail nobody listed' => [['users', 1, 'update', [], ['user_email' => 'a']], 'user_email'];
        yield 'text in a listed detail' => [['users', 1, 'update', [], ['status' => 'Ann Example']], 'status'];
        yield 'an address for a subject' => [['data-subject-requests', 1, 'erase', [], ['subject_ref' => 'email:ann@example.com']], 'subject_ref'];
    }

    /**
     * @dataProvider refused
     * @param array<int, mixed> $arguments
     */
    public function testALineHoldsOnlyWhatIsListed(array $arguments, string $says): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($says);
        AuditRecord::of(...$arguments);
    }

    /** What the refusal says must not repeat the value it refused. */
    public function testARefusalDoesNotRepeatTheValue(): void
    {
        foreach ([['users', 'hunter2 x', 'update'], ['users', 1, 'update', ['hunter2=1']], ['users', 1, 'update', [], ['status' => 'hunter2!']]] as $arguments) {
            try {
                AuditRecord::of(...$arguments);
                self::fail('taken');
            } catch (\InvalidArgumentException $e) {
                self::assertStringNotContainsString('hunter2', $e->getMessage());
            }
        }
    }

    public function testADataSubjectRequestIsOneLine(): void
    {
        $line = AuditRecord::of('data-subject-requests', 12, 'erase', ['customer_email'], [
            'request_type' => 'erasure', 'status' => 'done', 'subject_ref' => 'customer:0123456789abcdef', 'rows' => 7,
        ], 3);
        self::assertSame(['12', 'erase', ['customer_email'], 3, 7], [$line->entityId, $line->action, $line->fields, $line->accountId, $line->rows]);
    }

    public function testEveryEntityHasOneNameOfTheRightForm(): void
    {
        self::assertSame([], preg_grep('/\A[a-z][a-z0-9-]{1,63}\z/', AuditTables::entities(), PREG_GREP_INVERT));
        self::assertSame([], array_intersect(array_column(AuditTables::ENTITIES, 0), AuditTables::NAMED_BY_CALLERS));
    }
}
