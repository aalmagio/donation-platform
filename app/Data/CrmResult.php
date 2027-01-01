<?php

namespace App\Data;

final readonly class CrmResult
{
    public function __construct(
        public ?string $donorId = null,
        public ?string $donationId = null,
    ) {}
}
