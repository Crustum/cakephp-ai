<?php
declare(strict_types=1);

namespace Crustum\Ai\Responses\Data;

use ArrayAccess;
use Cake\Collection\Collection;
use LogicException;

/**
 * Citation Collection
 *
 * A Cake collection of citations with array-style read access.
 *
 * @extends \Cake\Collection\Collection<int, \Crustum\Ai\Responses\Data\Citation>
 * @implements \ArrayAccess<int, \Crustum\Ai\Responses\Data\Citation>
 */
class CitationCollection extends Collection implements ArrayAccess
{
    /**
     * @param iterable<\Crustum\Ai\Responses\Data\Citation> $citations Citations
     */
    public function __construct(iterable $citations = [])
    {
        parent::__construct($citations);
    }

    /**
     * @param mixed $offset Offset
     * @return bool
     */
    public function offsetExists(mixed $offset): bool
    {
        return isset(array_values($this->toList())[$offset]);
    }

    /**
     * @param mixed $offset Offset
     * @return \Crustum\Ai\Responses\Data\Citation|null
     */
    public function offsetGet(mixed $offset): ?Citation
    {
        $citation = array_values($this->toList())[$offset] ?? null;

        return $citation instanceof Citation ? $citation : null;
    }

    /**
     * @param mixed $offset Offset
     * @param mixed $value Value
     * @return void
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('CitationCollection is immutable; build a new Meta instead.');
    }

    /**
     * @param mixed $offset Offset
     * @return void
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('CitationCollection is immutable; build a new Meta instead.');
    }
}
