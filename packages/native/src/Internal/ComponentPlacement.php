<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Pam\Native\Element;

/**
 * Where a compiled component tag placed its component's element in the
 * owner's last render, with what the call site applied to it (class,
 * attributes, static slot), so the owner can place a new element of that
 * component without running its template (see GranularRender).
 *
 * A builder placement (built(): a component passed as a child to an element
 * builder such as Column::make()) records the element exactly as the builder
 * put it in the tree: the component's own element, or its copy with the
 * positional identity slot withChildren() gives children next to holes.
 *
 * @internal
 */
final class ComponentPlacement
{
    /**
     * @param array<string, mixed> $values evaluated attribute values of the tag
     * @param array<string, mixed> $data render data at the tag
     * @param array<string, string|bool> $authored attributes as authored
     */
    public function __construct(
        public readonly object $owner,
        public readonly string $tag,
        public readonly array $values,
        public readonly array $data,
        public readonly array $authored,
        public readonly ?string $resolvedClass,
        public readonly mixed $sheet,
        /** StyleVariables revision of a tag placement (a change renders every component anyway). */
        public readonly int $styleRevision,
        /** Render pass of the owner's real render that placed it. */
        public int $pass,
        public string $slot,
        public Element $element,
        public Element $decorated,
        public Element $placed,
        /** True for a builder placement (see built()). */
        public readonly bool $built = false,
        /** Positional slot withChildren() gives an unslotted element next to holes (builder placements). */
        public ?string $holeSlot = null,
    ) {
    }

    /**
     * A component placed by Element::withChildren() during $owner's render
     * (the owner's next renders update it in place; `decorated` is unused).
     */
    public static function built(object $owner, int $pass, Element $element, Element $placed, ?string $holeSlot): self
    {
        return new self($owner, '', [], [], [], null, null, 0, $pass, '', $element, $element, $placed, true, $holeSlot);
    }

    /** The element withChildren() would place for a new element of the component (builder placements). */
    public function placeBuilt(Element $element): Element
    {
        $placed = $this->holeSlot !== null && $element->identitySlot() === null
            ? $element->withIdentitySlot($this->holeSlot)
            : $element;
        $this->element = $element;
        $this->placed = $placed;

        return $placed;
    }
}
