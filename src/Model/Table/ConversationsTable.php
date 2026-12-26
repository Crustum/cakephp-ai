<?php
declare(strict_types=1);

namespace Crustum\Ai\Model\Table;

use Cake\Core\Configure;
use Cake\ORM\Table;
use Cake\Validation\Validator;
use Crustum\Ai\Model\Entity\Conversation;
use Override;
use Throwable;

/**
 * Conversations table.
 *
 * @method \Crustum\Ai\Model\Entity\Conversation newEmptyEntity()
 * @method \Crustum\Ai\Model\Entity\Conversation newEntity(array<string, mixed> $data, array<string, mixed> $options = [])
 * @method \Crustum\Ai\Model\Entity\Conversation get(mixed $primaryKey, array<string, mixed> $options = [])
 * @method \Crustum\Ai\Model\Entity\Conversation saveOrFail(\Cake\Datasource\EntityInterface $entity, array<string, mixed> $options = [])
 */
class ConversationsTable extends Table
{
    /**
     * @return string
     */
    #[Override]
    public static function defaultConnectionName(): string
    {
        return (string)Configure::read('Ai.conversations.connection', 'default');
    }

    /**
     * @param array<string, mixed> $config Table configuration.
     * @return void
     */
    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable((string)Configure::read('Ai.conversations.tables.conversations', 'agent_conversations'));
        $this->setEntityClass(Conversation::class);
        $this->setPrimaryKey('id');
        $this->setDisplayField('title');

        $this->hasMany('ConversationMessages', [
            'className' => ConversationMessagesTable::class,
            'foreignKey' => 'conversation_id',
            'propertyName' => 'messages',
        ]);
    }

    /**
     * Batch-resolve participants for a set of conversations.
     *
     * Groups conversations by participant type, loads each type's
     * participants with a single `IN` query, and memoises the result on
     * every conversation (unresolvable types/rows memoise null), so
     * later `participant` access needs no further queries.
     *
     * @param iterable<\Crustum\Ai\Model\Entity\Conversation> $conversations Conversations to load participants for
     * @return void
     */
    public function loadParticipants(iterable $conversations): void
    {
        $grouped = [];

        foreach ($conversations as $conversation) {
            $type = $conversation->participant_type;
            $id = $conversation->participant_id;

            if (!is_string($type) || $type === '' || $id === null || $id === '') {
                continue;
            }

            $grouped[$type][(string)$id][] = $conversation;
        }

        foreach ($grouped as $byId) {
            $representative = $byId[array_key_first($byId)][0];
            $table = $representative->participantTable();

            $resolvedById = [];

            if ($table instanceof Table) {
                try {
                    $primaryKey = $table->getPrimaryKey();
                    $primaryKey = is_array($primaryKey) ? $primaryKey[0] : $primaryKey;

                    foreach ($table->find()->where([$primaryKey . ' IN' => array_keys($byId)])->all() as $entity) {
                        $resolvedById[(string)$entity->get($primaryKey)] = $entity;
                    }
                } catch (Throwable) {
                    $resolvedById = [];
                }
            }

            foreach ($byId as $id => $group) {
                foreach ($group as $conversation) {
                    $conversation->setResolvedParticipant($resolvedById[$id] ?? null);
                }
            }
        }
    }

    /**
     * @param \Cake\Validation\Validator $validator Validator instance.
     * @return \Cake\Validation\Validator
     */
    #[Override]
    public function validationDefault(Validator $validator): Validator
    {
        $validator
            ->scalar('id')
            ->maxLength('id', 36)
            ->requirePresence('id', 'create')
            ->notEmptyString('id')
            ->scalar('title')
            ->requirePresence('title', 'create')
            ->notEmptyString('title');

        return $validator;
    }
}
