<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class GlobalHadithNumberGenerator
{
    public static function next(string $connection = 'pgsql_direct'): string
    {
        $row = DB::connection($connection)->selectOne("SELECT nextval('hadith_global_number_seq') AS seq");
        $seq = is_object($row) && isset($row->seq) ? (int) $row->seq : 1;

        return sprintf('EHD-%010d', $seq);
    }
}
