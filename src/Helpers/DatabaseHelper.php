<?php

namespace UksusoFF\WebtreesModules\Reminder\Helpers;

use Fisharebest\Webtrees\DB;

class DatabaseHelper
{
    public function getUserList(int $start, int $length): array
    {
        return [
            DB::query()
                ->select('user_id', 'real_name', 'email')
                ->from('user')
                ->whereGreaterThan('user_id', 0)
                ->skip($start)
                ->take($length)
                ->get(),
            DB::query()
                ->from('user')
                ->whereGreaterThan('user_id', 0)
                ->count(),
        ];
    }
}
