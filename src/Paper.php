<?php

declare(strict_types=1);

namespace Simps\Memobird;

final class Paper
{
    /** @var list<string> */
    private array $parts = [];

    public function text(string $text): self
    {
        $this->parts[] = 'T:' . Input::encode($text);

        return $this;
    }

    public function image(Bitmap $bitmap): self
    {
        $this->parts[] = 'P:' . $bitmap->base64;

        return $this;
    }

    public function content(): string
    {
        return Input::required(implode('|', $this->parts), 'Paper');
    }
}
