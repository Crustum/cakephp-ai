<?php
declare(strict_types=1);

namespace Crustum\Ai\Responses;

use ArrayAccess;
use Cake\Collection\Collection;
use Crustum\Ai\Responses\Data\GeneratedImage;
use LogicException;

/**
 * Indexed list of generated images with array-style access.
 *
 * A Cake collection of images: `first()`/`last()` return null on an
 * empty list (like the source collection semantics this port follows),
 * and numeric offsets read through ArrayAccess.
 *
 * @extends \Cake\Collection\Collection<int, \Crustum\Ai\Responses\Data\GeneratedImage>
 * @implements \ArrayAccess<int, \Crustum\Ai\Responses\Data\GeneratedImage>
 */
class ImageList extends Collection implements ArrayAccess
{
    /**
     * @param array<int, \Crustum\Ai\Responses\Data\GeneratedImage> $images Generated images
     */
    public function __construct(array $images = [])
    {
        parent::__construct($images);
    }

    /**
     * Get the first image in the list, or null when empty.
     *
     * @return \Crustum\Ai\Responses\Data\GeneratedImage|null
     */
    public function first(): ?GeneratedImage
    {
        $first = parent::first();

        return $first instanceof GeneratedImage ? $first : null;
    }

    /**
     * Get the last image in the list, or null when empty.
     *
     * @return \Crustum\Ai\Responses\Data\GeneratedImage|null
     */
    public function last(): ?GeneratedImage
    {
        $last = parent::last();

        return $last instanceof GeneratedImage ? $last : null;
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
     * @return \Crustum\Ai\Responses\Data\GeneratedImage|null
     */
    public function offsetGet(mixed $offset): ?GeneratedImage
    {
        $image = array_values($this->toList())[$offset] ?? null;

        return $image instanceof GeneratedImage ? $image : null;
    }

    /**
     * @param mixed $offset Offset
     * @param mixed $value Value
     * @return void
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('ImageList is immutable; build a new ImageResponse instead.');
    }

    /**
     * @param mixed $offset Offset
     * @return void
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('ImageList is immutable; build a new ImageResponse instead.');
    }
}
