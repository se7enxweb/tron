<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Where the layout write units of the program "layout" work: the installation's Exponential Layouts
 * (tronLayoutEditKernelSource, on expLayoutsCore*Service and the persistence classes), or arrays in tests
 * (tronLayoutEditArraySource).
 *
 * A layout row is array( id, identifier, name, layout_type, shared (bool), status (1 draft, 2 published), modified ).
 * A layout identifier has at most one published row and at most one draft row.
 * A zone is array( id, layout_id, identifier, position, linked_layout_id (0 when not linked), linked_zone ('' when not
 * linked) ); a zone is linked only when both are set (expLayoutsZone::isLinked()).
 * A block is array( id, zone_id, layout_id, parent_id (0 at the top of the zone), placeholder, position (0 first),
 * definition, name, view_type, item_view_type, parameters (name => stored string) ).
 * A rule is array( id, layout_id, priority, enabled (bool), targets (list of type, value), conditions (list of type,
 * value) ).
 *
 * The tools (tronLayoutEditTools) decide and check every change; the source only reads and writes.
 */
interface tronLayoutEditSource
{
    const DRAFT = 1, PUBLISHED = 2;

    public function available(): bool;

    public function reason(): string;

    /** identifier => array( name, group (site, admin, mail), zones (zone identifiers in order) ) */
    public function layoutTypes(): array;

    /**
     * identifier => array( name, groups (the layout groups it may be used in), view_types, item_view_types,
     * is_container, parameters => name => array( type, name, default, min, max, options (the allowed values of a
     * select or multiselect) ) ). Parameter names are flat (a compound parameter's parts as "link:link_type").
     */
    public function blockTypes(): array;

    public function layoutById( int $id ): ?array;

    public function layoutByIdentifier( string $identifier, int $status ): ?array;

    /** The zones of a layout row, by position. */
    public function zones( int $layoutId ): array;

    /** Every block of a zone row (nested ones too), by parent, then position. */
    public function blocks( int $zoneId ): array;

    public function block( int $blockId ): ?array;

    /** The zones of other layouts that link to a layout: array( layout_id, identifier, status, zone ). */
    public function linkingZones( int $layoutId ): array;

    /** Every rule, the resolver's order (priority, highest first). */
    public function rules(): array;

    public function rule( int $ruleId ): ?array;

    /** array( targets => target types, conditions => condition types ) the resolver knows */
    public function ruleTypes(): array;

    /** The priority a new rule gets by default: above every existing one. */
    public function nextPriority(): int;

    /** The kernel's read check of a node for the user (a block parameter that names a node). */
    public function canReadNode( int $nodeId, int $userId ): bool;

    /** A new layout row as a draft, with the zones of its type. Returns the row. */
    public function createLayout( string $identifier, string $name, string $layoutType, bool $shared ): array;

    /** A draft of a published layout row: its zones, links, blocks, parameters and collections copied. Returns it. */
    public function createDraft( int $publishedId ): array;

    /** The draft becomes the published layout (the published row keeps its id). Returns the published row. */
    public function publishDraft( int $draftId ): array;

    /** Removes the draft row; a layout without a published row goes with it (its rules are disabled). */
    public function discardDraft( int $draftId ): void;

    public function linkZone( int $zoneId, int $linkedLayoutId, string $linkedZone ): void;

    public function unlinkZone( int $zoneId ): void;

    /** A block at the top of a zone at $position (0 first; the others move down). Returns its id. */
    public function addBlock( int $zoneId, string $definition, string $name, string $viewType, string $itemViewType, array $parameters, int $position ): int;

    /** $attributes: name, view_type, item_view_type; $parameters: name => stored string, or null to remove it. */
    public function updateBlock( int $blockId, array $attributes, array $parameters ): void;

    /** A top-level block to $position (0 first) of a zone row of the same layout row. */
    public function moveBlock( int $blockId, int $zoneId, int $position ): void;

    /** Removes a block with its child blocks, parameters and collections; the positions after it close up. */
    public function removeBlock( int $blockId ): void;

    /** Returns the new rule's id. */
    public function addRule( int $layoutId, int $priority, bool $enabled, array $targets, array $conditions ): int;

    /** $attributes: layout_id, priority; $targets and $conditions replace the rule's when not null. */
    public function updateRule( int $ruleId, array $attributes, ?array $targets, ?array $conditions ): void;

    public function setRuleEnabled( int $ruleId, bool $enabled ): void;

    public function removeRule( int $ruleId ): void;

    /**
     * The layouts the resolver falls back to when no rule matches: identifier => the setting that names it
     * (explayouts.ini [ResolverSettings] DefaultLayout, [AdminLayoutSettings] DefaultLayout).
     */
    public function defaultLayouts(): array;

    /** What the blocks hold besides their rows: array( parameters, translations, collections, items ) counts. */
    public function blockData( array $blockIds ): array;

    /**
     * Removes one layout row for good with the installation's own delete: its zones, blocks, parameters and
     * collections; rules pointing at it are disabled and zones linked to it are unlinked; the resolver cache is cleared.
     */
    public function deleteLayout( int $layoutId ): void;

    /** A copy of a layout row as a new draft (zones, links, blocks, parameters, collections). Returns the draft row. */
    public function copyLayout( int $layoutId, string $identifier, string $name, bool $shared ): array;

    /** $attributes of a draft row: name, shared. */
    public function updateLayout( int $draftId, array $attributes ): void;
}
