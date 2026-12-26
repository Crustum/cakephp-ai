<?php
declare(strict_types=1);

namespace Crustum\Ai\Event;

use Cake\Event\Event;
use ReflectionClass;

/**
 * Base AI event class for CakePHP event dispatching.
 *
 * @template TSubject of object
 * @extends \Cake\Event\Event<TSubject>
 */
abstract class AiEvent extends Event
{
    /**
     * Event name. Concrete events declare their literal name here;
     * subclasses without a declaration fall back to a derived name.
     */
    protected const NAME = null;

    /**
     * Memoised fallback names for subclasses without a declared name.
     *
     * @var array<string, string>
     */
    private static array $eventNameCache = [];

    /**
     * Constructor.
     *
     * @param array<string, mixed> $data Event payload
     * @param TSubject|null $subject Subject the event applies to
     */
    public function __construct(array $data = [], ?object $subject = null)
    {
        parent::__construct(static::eventName(), $subject, $data);
    }

    /**
     * Get the CakePHP event name for this event class.
     *
     * @return string
     */
    public static function eventName(): string
    {
        if (is_string(static::NAME) && static::NAME !== '') {
            return static::NAME;
        }

        $class = static::class;

        return self::$eventNameCache[$class] ??= 'Ai.' . lcfirst((new ReflectionClass($class))->getShortName());
    }
}
