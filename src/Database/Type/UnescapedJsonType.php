<?php
declare(strict_types=1);

namespace Crustum\Ai\Database\Type;

use Cake\Database\Type\JsonType;

/**
 * Json type that stores Unicode and slashes unescaped.
 */
class UnescapedJsonType extends JsonType
{
    /**
     * Constructor.
     *
     * @param string|null $name Type name
     */
    public function __construct(?string $name = null)
    {
        parent::__construct($name);
        $this->setEncodingOptions(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
