<?php
declare(strict_types=1);

namespace Crustum\Ai\Approvals;

use Cake\Collection\CollectionInterface;
use Cake\Http\Exception\HttpException;
use Cake\Http\Response;
use Override;

/**
 * Thrown when resume decisions do not match pending tool approvals.
 *
 * Extends Cake's HTTP exception with a 409 status so the framework's
 * error renderer turns it into a Conflict response automatically.
 * (Cake never invokes an exception render() hook automatically; the
 * method below is kept for callers that render it manually.)
 */
class ApprovalMismatchException extends HttpException
{
    /**
     * @inheritDoc
     */
    #[Override]
    protected int $defaultCode = 409;

    /**
     * @param string $message Exception message
     * @param \Cake\Collection\CollectionInterface<int, \Crustum\Ai\Approvals\PendingApproval> $pendingApprovals Pending approvals
     */
    public function __construct(string $message, public CollectionInterface $pendingApprovals)
    {
        parent::__construct($message);
    }

    /**
     * Render the exception as a 409 response carrying the pending approvals.
     *
     * @return \Cake\Http\Response
     */
    public function render(): Response
    {
        return new Response([
            'body' => (string)json_encode([
                'message' => $this->getMessage(),
                'approvals' => array_map(
                    fn(PendingApproval $approval): array => $approval->toArray(),
                    $this->pendingApprovals->toList(),
                ),
            ]),
            'status' => 409,
            'type' => 'application/json',
        ]);
    }
}
