<?php
declare(strict_types=1);

namespace Crustum\Ai\Model\Entity;

use Cake\Datasource\EntityInterface;
use Cake\ORM\Entity;
use Cake\ORM\Table;
use Cake\ORM\TableRegistry;
use Cake\Utility\Inflector;
use InvalidArgumentException;
use Override;
use Throwable;

/**
 * Conversation entity.
 *
 * @property string $id
 * @property string|int|null $participant_id
 * @property string|null $participant_type
 * @property string $title
 * @property \Cake\I18n\DateTime|null $created
 * @property \Cake\I18n\DateTime|null $modified
 * @property list<\Crustum\Ai\Model\Entity\ConversationMessage>|null $messages
 * @property list<\Crustum\Ai\Model\Entity\ConversationMessage>|null $conversation_messages
 * @property object|null $participant
 */
class Conversation extends Entity
{
    /**
     * @var array<string, bool>
     */
    #[Override]
    protected array $patchable = [
        'id' => true,
        'participant_id' => true,
        'participant_type' => true,
        'title' => true,
        'created' => true,
        'modified' => true,
        'conversation_messages' => true,
        'messages' => true,
    ];

    /**
     * Resolve the participant_type discriminator to record for the participant.
     *
     * @param object $participant Conversation participant
     * @return string
     */
    public static function participantType(object $participant): string
    {
        return $participant::class;
    }

    /**
     * Resolve the participant_id key to record for the participant.
     *
     * @param object $participant Conversation participant
     * @return string|int
     */
    public static function participantKey(object $participant): string|int
    {
        if ($participant instanceof EntityInterface && $participant->has('id')) {
            $key = $participant->get('id');

            if ($key !== null && $key !== '') {
                return is_int($key) ? $key : (string)$key;
            }
        }

        if (isset($participant->id)) {
            return is_int($participant->id) ? $participant->id : (string)$participant->id;
        }

        throw new InvalidArgumentException(
            'The conversation participant must expose an [id] property or field.',
        );
    }

    /**
     * Memoised participant resolution, keyed by the type/id it was resolved for.
     */
    private ?object $resolvedParticipant = null;

    private ?string $resolvedParticipantKey = null;

    /**
     * Resolve the conversation participant through its polymorphic relationship.
     *
     * The result is memoised per participant type/id pair, so repeated
     * access does not re-query; changing the participant key re-resolves.
     *
     * @return object|null
     */
    protected function _getParticipant(): ?object
    {
        $key = $this->participantCacheKey();

        if ($key === null) {
            return null;
        }

        if ($this->resolvedParticipantKey === $key) {
            return $this->resolvedParticipant;
        }

        $table = $this->resolveParticipantTable();

        $resolved = $table instanceof Table
            ? $table->find()
                ->where([$table->getPrimaryKey() => $this->participant_id])
                ->first()
            : null;

        $this->resolvedParticipant = $resolved;
        $this->resolvedParticipantKey = $key;

        return $resolved;
    }

    /**
     * Store an externally resolved participant (see ConversationsTable::loadParticipants()).
     *
     * @param object|null $participant Participant entity or null when unresolvable
     * @return void
     */
    public function setResolvedParticipant(?object $participant): void
    {
        $this->resolvedParticipant = $participant;
        $this->resolvedParticipantKey = $this->participantCacheKey();
    }

    /**
     * Resolve the table for the stored participant type.
     *
     * @return \Cake\ORM\Table|null
     */
    public function participantTable(): ?Table
    {
        return $this->resolveParticipantTable();
    }

    /**
     * Cache key for the memoised participant resolution.
     *
     * @return string|null
     */
    protected function participantCacheKey(): ?string
    {
        $type = $this->participant_type;
        $id = $this->participant_id;

        if (!is_string($type) || $type === '' || $id === null || $id === '') {
            return null;
        }

        return $type . '#' . $id;
    }

    /**
     * Resolve the table for the configured participant type.
     *
     * @return \Cake\ORM\Table|null
     */
    protected function resolveParticipantTable(): ?Table
    {
        $type = $this->participant_type;

        if (class_exists($type) && is_subclass_of($type, EntityInterface::class)) {
            $position = strrpos($type, '\\');

            $namespace = $position !== false ? substr($type, 0, $position) : '';
            $shortName = $position !== false ? substr($type, $position + 1) : $type;

            $tableClass = str_replace('\\Entity', '\\Table', $namespace)
                . '\\' . Inflector::pluralize($shortName) . 'Table';

            if (class_exists($tableClass)) {
                return TableRegistry::getTableLocator()->get($tableClass);
            }
        }

        try {
            return TableRegistry::getTableLocator()->get($type);
        } catch (Throwable) {
            return null;
        }
    }
}
