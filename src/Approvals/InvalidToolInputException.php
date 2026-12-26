<?php
declare(strict_types=1);

namespace Crustum\Ai\Approvals;

use Cake\Collection\CollectionInterface;
use Cake\Http\Response;
use Crustum\Ai\Exception\ValidationException;

/**
 * Invalid Tool Input Exception
 *
 * Thrown when a submission answering an input pause fails validation.
 * Carries every pause the caller must answer again, so a client can
 * re-render each one; the refused submission records no failed turn
 * and the pauses stay open.
 *
 * Carries a 422 status (inherited from ValidationException) so the
 * framework's error renderer turns it into an Unprocessable response
 * automatically. (Cake never invokes an exception render() hook
 * automatically; the method below is kept for callers that render it
 * manually, mirroring ApprovalMismatchException.)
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
     * Render the exception as a 422 response carrying the errors and the pauses to answer again.
     *
     * @return \Cake\Http\Response
     */
    public function render(): Response
    {
        return new Response([
            'body' => (string)json_encode([
                'message' => $this->getMessage(),
                'errors' => $this->errors(),
                'approvals' => $this->pendingApprovals instanceof CollectionInterface
                    ? array_map(
                        fn(PendingApproval $approval): array => $approval->toArray(),
                        $this->pendingApprovals->toList(),
                    )
                    : [],
            ]),
            'status' => $this->getCode(),
            'type' => 'application/json',
        ]);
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
