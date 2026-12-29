<?php

declare(strict_types=1);

namespace Simps\Memobird;

final class Paper
{
    /** @var list<string|Bitmap> Keep UTF-8 until the client chooses the output format. */
    private array $parts = [];

    public function text(string $text): self
    {
        $this->parts[] = Input::text($text);

        return $this;
    }

    public function image(Bitmap $bitmap): self
    {
        $this->parts[] = $bitmap;

        return $this;
    }

    public function content(?TextRenderer $renderer = null): string
    {
        $encoded = [];
        foreach ($this->parts as $part) {
            if (is_string($part) && $renderer !== null) {
                $part = $renderer->render($part);
            }
            $encoded[] = $part instanceof Bitmap ? 'P:' . $part->base64 : 'T:' . Input::encode($part);
        }

        return Input::required(implode('|', $encoded), 'Paper');
    }
}
