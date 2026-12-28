<?php

namespace App\Services\Products;

/** Shared advisory convention for AI-authored product attributes. */
final class ProductAttributeConvention
{
    /**
     * How a value is written, for every agent that writes one (decision of 2026-12-27): the one place of these words. An
     * instruction that said it in its own way («keep units as published») made a filter row of every notation of one fact.
     */
    public const string VALUES = <<<'PROMPT'
        How the value of a characteristic is written (one fact is one row of the shop's filter):
        - The forms and the dictionary name each characteristic's type and unit: "data_rate (Data rate; number in MT/s)".
          The value of a characteristic with a unit is one number in that unit, and it stands first: "3200 MT/s", "450 W".
        - Another notation of the same quantity is converted into that unit and not repeated in brackets: DDR4-3200,
          PC4-25600 and 3200 MHz are all "3200 MT/s", and 3.4 GHz is "3400 MHz" under a characteristic in MHz. Convert only
          what names exactly the same quantity and comes out exact, never guess or round: anything else stays as published.
        - A capacity stays in the unit it is published in: "1 TB" and "1.92 TB" are right under a characteristic in GB, the shop
          counts them itself.
        - A note in round brackets follows only when it adds a fact: "32 GB (2 × 16 GB)". A synonym, an expansion of an
          abbreviation or a second notation is no note: "RDIMM", not "RDIMM (registered DIMM)".
        - The source's own wording belongs in the source excerpt, copied exactly as published, never in the value.
        - One fact stands under one key: the key the form or the dictionary already has for it, never a second one.
        - Model codes and part numbers stay exactly as published.
        PROMPT;

    public static function instructions(): string
    {
        return <<<'PROMPT'
            Attribute convention (preferred organization, not a completeness or approval requirement):
            When a product component has several known properties, prefer one shared group for that
            component and a separate attribute for each parameter. Apply this to any product category.
            For example, Graphics contains GPU model, GPU memory capacity, GPU memory type and GPU
            memory bus width; system RAM belongs to Memory. Do not pack these facts into one GPU value.
            If the product IS a component (a graphics card, CPU, RAM module or SSD), the corresponding
            group describes the product's own properties. Do not invent a nested component or unrelated
            laptop groups. Keep product brand/model/SKU in their identity fields; a GPU chip model is
            distinct from the retail graphics card's brand/model. Use only flat groups, never subgroups.
            Reuse existing semantic attribute keys, labels and group assignments; a key without a group may get one.
            Preserve this task's established headline keys such as cpu/gpu/ram/storage; do not create
            duplicate aliases. For new granular facts use stable component-qualified snake_case keys
            where the schema supports keys, and concise, globally unambiguous labels such as GPU memory
            capacity, not a generic Capacity or Model that could match another component's definition.
            Separate numeric value and unit when the schema has a unit field; otherwise include the unit
            in the value. Distinguish installed versus maximum capacity and different component instances
            (e.g. integrated/discrete GPU, first/second drive); never merge incompatible configurations.
            Include only supported or explicitly operator-supplied facts, at their actual precision.
            Unknown details may stay absent; never invent facts or delay a usable result for this convention.
            Stay within the requested edit/research scope and output schema. Do not regroup existing data,
            add facts during translation, or weaken evidence and operator-approval rules.
            PROMPT."\n\n".self::VALUES;
    }
}
