<?php

namespace RingleSoft\LaravelProcessApproval\Exceptions;

use Exception;

class ApprovalFlowExistsException extends Exception
{
    public static function create(string $name, string $flow, ?string $group = null): static
    {
        if ($group !== null) {
            return new static("The flow `{$name}` can't be created. Another flow for the model `{$flow}` and group `{$group}` already exists.");
        }
        return new static("The flow `{$name}` can't be created. Another flow for the model `{$flow}` already exists.");
    }
}
