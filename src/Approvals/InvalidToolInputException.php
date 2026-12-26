<?php
declare(strict_types=1);

namespace Crustum\Ai\Approvals;

use Cake\Collection\CollectionInterface;
use Crustum\Ai\Exception\ValidationException;

/**
 * Invalid Tool Input Exception
 *
 * Thrown when a submission answering an input pause fails validation.
 * Carries every pause the caller must answer again, so a client can
 * re-render each one; the refused submission records no failed turn
 * and the pauses stay open.
 */
class InvalidToolInputException extends ValidationException
{
    /**
     * The pauses a retry must answer again, or null when not carried.
     *
     * @var \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Approvals\PendingApproval>|null
     */
    public ?CollectionInterface $pendingApprovals = null;

    /**
     * Create an exception for the given errors, carrying the pauses the caller must answer again.
     *
     * @param array<string, array<int, string>> $errors Validation errors keyed by field
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Approvals\PendingApproval> $pendingApprovals The pauses to answer again
     * @return self
     */
    public static function withPendingApprovals(array $errors, CollectionInterface $pendingApprovals): self
    {
        $exception = new self($errors, self::firstMessage($errors));
        $exception->pendingApprovals = $pendingApprovals;

        return $exception;
    }

    /**
     * Get the first validation error message as the exception message.
     *
     * @param array<string, mixed> $errors Validation errors keyed by field
     * @return string
     */
    protected static function firstMessage(array $errors): string
    {
        foreach ($errors as $messages) {
            foreach ((array)$messages as $message) {
                if (is_string($message) && $message !== '') {
                    return $message;
                }
            }
        }

        return 'The given data was invalid.';
    }
}
