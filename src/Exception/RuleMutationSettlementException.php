<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;
use Throwable;

/**
 * Signals that a Rule effect or lifecycle command failed and the shared
 * persistence layer could not confirm the state of the connection.
 *
 * The caller must stop using the PDO connection and reconcile the stored Rule
 * on a new connection. The original failure is always the previous cause.
 */
final class RuleMutationSettlementException extends SystemMaatifyException implements EligibilityExceptionInterface
{
    /** Wraps the original failure of the unconfirmed command. */
    public function __construct(Throwable $previous)
    {
        parent::__construct(
            'The Eligibility Rule mutation outcome could not be confirmed. Discard the PDO connection.',
            0,
            $previous,
        );
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
