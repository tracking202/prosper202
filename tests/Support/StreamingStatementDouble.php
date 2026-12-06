<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A statement double that also reads unbuffered: bind_result() and fetch()
 * hand out the rows its get_result() answers, each row's values in their
 * order, as the server hands out the SELECT's columns. TestCase mocks the
 * rest; a stand-in for a server says nothing about how much a real read
 * holds, which only a run against a server shows.
 */
abstract class StreamingStatementDouble extends \mysqli_stmt
{
    /** @var list<mixed> */
    private array $bound = [];

    private ?\mysqli_result $streamed = null;

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- mysqli's own name
    public function bind_result(mixed &...$vars): bool
    {
        $this->bound = [];
        foreach ($vars as $i => &$var) {
            $this->bound[$i] = &$var;
        }

        return true;
    }

    public function fetch(): ?bool
    {
        if ($this->streamed === null) {
            $result = $this->get_result();
            if ($result === false) {
                return false;
            }
            $this->streamed = $result;
        }
        $row = $this->streamed->fetch_assoc();
        if (!is_array($row)) {
            return null;
        }
        foreach (array_values($row) as $i => $value) {
            if (array_key_exists($i, $this->bound)) {
                $this->bound[$i] = $value;
            }
        }

        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- mysqli's own name
    public function free_result(): void
    {
        $this->streamed = null;
    }
}
