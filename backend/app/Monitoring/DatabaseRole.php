<?php

declare(strict_types=1);

namespace App\Monitoring;

use Illuminate\Support\Facades\DB;

/** What the role the app connects with may do. A class of its own, because the tests connect as a superuser. */
class DatabaseRole
{
    /** It can read and write rows, but not empty, drop or make tables (AC-73). */
    public function isLimited(): bool
    {
        return (bool) DB::scalar(<<<'SQL'
            SELECT NOT rolsuper
                AND NOT has_schema_privilege('public', 'CREATE')
                AND NOT EXISTS (
                    SELECT 1 FROM pg_class
                    WHERE relkind IN ('r', 'p') AND relnamespace = 'public'::regnamespace
                        AND (pg_has_role(relowner, 'USAGE') OR has_table_privilege(oid, 'TRUNCATE'))
                )
            FROM pg_roles WHERE rolname = current_user
            SQL);
    }
}
