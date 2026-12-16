<?php

namespace App\Models\Concerns;

trait HasDisplayNumber
{
    abstract protected function documentNumberColumn(): string;

    /**
     * Numero sequencial do documento; registros antigos, sem numero, mostram o id.
     */
    public function getDisplayNumberAttribute(): string
    {
        $number = trim((string) $this->getAttribute($this->documentNumberColumn()));

        return $number !== '' ? $number : '#'.$this->getKey();
    }
}
