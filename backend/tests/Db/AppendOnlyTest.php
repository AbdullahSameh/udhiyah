<?php

declare(strict_types=1);

use App\Domain\Audit\AuditService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('forbids updating or deleting audit logs', function () {
    $log = app(AuditService::class)->record(actor(), 'x', 'season', 1);
    expect(fn () => DB::table('audit_logs')->where('id', $log->id)->update(['action' => 'y']))->toThrow(QueryException::class, 'append_only');
    expect(fn () => DB::table('audit_logs')->where('id', $log->id)->delete())->toThrow(QueryException::class, 'append_only');
});
