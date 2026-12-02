<?php

namespace Pantono\Storage\Model;

class UploadRules
{
    /**
     * @param string[]|null $allowedMimeTypes Null permits any detected type; an empty array permits none.
     */
    public function __construct(
        public readonly ?array $allowedMimeTypes = null,
        public readonly ?int $maxBytes = null
    ) {
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new \InvalidArgumentException('Maximum upload size cannot be negative');
        }
    }
}