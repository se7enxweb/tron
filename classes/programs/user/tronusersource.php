<?php
/**
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tron
 */

/**
 * Where the program "user" reads accounts: the installation's kernel (tronUserKernelSource), or an array in tests
 * (tronUserArraySource). Every read is as the calling user: groups and users the user may not read (content/read on
 * their objects) are left out, as in the admin's user tree.
 *
 * A group is array( id, node_id, parent_node_id, name, groups (direct subgroups), users (direct users) ). A user is
 * array( id, node_id, login, name, email, enabled, groups => list of array( id, name ), created, last_visit ). A
 * source never reads password hashes, password salts or addresses of the last login.
 */
interface tronUserSource
{
    public function available(): bool;

    public function reason(): string;

    /** The node of the top of the user tree. */
    public function rootNodeId(): int;

    /** A group by node id, if the user may read it. */
    public function group( int $nodeId, int $userId ): ?array;

    /** array( total, items ) of the groups under a group node (direct children, or the whole subtree), as the user may read them. */
    public function groups( int $parentNodeId, bool $subtree, int $limit, int $offset, int $userId ): array;

    /** array( total, items ) of the users under a group node, as the user may read them; $enabled null: all. */
    public function users( int $groupNodeId, bool $subtree, ?bool $enabled, int $limit, int $offset, int $userId ): array;

    /** One account by object id or login, if the user may read it. */
    public function user( ?int $id, ?string $login, int $userId ): ?array;
}
