<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** CredSSP pernah ditawarkan padahal pustakanya tidak ada di eksekutor, jadi tidak pernah berfungsi. */
    public function up(): void
    {
        DB::table('servers')->where('winrm_transport', 'credssp')->update(['winrm_transport' => 'ntlm']);
    }

    public function down(): void {}
};
