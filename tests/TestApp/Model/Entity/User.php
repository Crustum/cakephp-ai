<?php
declare(strict_types=1);

namespace TestApp\Model\Entity;

use Cake\ORM\Entity;
use Override;

/**
 * User entity for conversation relationship tests.
 *
 * @property int $id
 * @property string $name
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property \Crustum\Ai\Model\Entity\Conversation[] $conversations
 */
class User extends Entity
{
    /**
     * @var array<string, bool>
     */
    #[Override]
    protected array $patchable = [
        'name' => true,
        'created' => true,
        'modified' => true,
        'conversations' => true,
    ];
}
