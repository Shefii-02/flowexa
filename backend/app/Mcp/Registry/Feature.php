<?php

namespace App\Mcp\Registry;

/** One registry feature (a resource operation or action) as the Features page sees it: same shape as a tool. */
class Feature
{
    public function __construct(private readonly string $name, private readonly array $def) {}

    public function name(): string { return $this->name; }
    public function label(): string { return $this->def['label']; }
    public function description(): string { return $this->def['description']; }
    public function scope(): string { return $this->def['scope']; }
    public function moduleKey(): ?string { return $this->def['module']; }
    public function alwaysOn(): bool { return false; }

    /** @return Feature[] */
    public static function all(): array
    {
        $out = [];
        foreach (Resources::features() as $name => $def) { $out[] = new self($name, $def); }

        return $out;
    }
}
