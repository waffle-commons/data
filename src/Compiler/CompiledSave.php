<?php

declare(strict_types=1);

namespace Waffle\Commons\Data\Compiler;

/**
 * What saving a row under its identity takes on a dialect whose upsert is not limited to the identity (MySQL,
 * MariaDB): the statements the executor runs in this order, in one transaction, until the row is saved.
 *
 * @internal Built by {@see SQLWriteCompiler::compileSave()} for the statement executor of {@see
 *           \Waffle\Commons\Data\Repository\SQLRepository}; not part of the component's public API.
 */
final readonly class CompiledSave
{
    /**
     * @param CompiledWrite $reserve Inserts the row, unless a record already holds its identity or one of its unique
     *                               values: that record is then locked, and left as it is.
     * @param CompiledWrite $update  Gives the row's values to the record of the identity, and to no other.
     * @param CompiledQuery $lookUp  One row when a record holds the identity, read as the table is now.
     * @param CompiledWrite $insert  The plain insert, which fails with the server's own error when another record
     *                               holds a unique value.
     */
    public function __construct(
        public CompiledWrite $reserve,
        public CompiledWrite $update,
        public CompiledQuery $lookUp,
        public CompiledWrite $insert,
    ) {}
}
