<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Retrait cash, guichet (V2-H13, spec § 2.5, décidé le 23/12) : numéros de pièce faux saisis par le caissier pour un
| code. Au 3e, le code est bloqué : le joueur annule et refait une demande. Chaque essai faux est aussi dans le journal
| du PDV (4 derniers caractères seulement). Colonne ajoutée à 0 : aucune donnée existante modifiée.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_withdrawal_codes', function (Blueprint $table) {
            $table->unsignedSmallInteger('id_failures')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('pos_withdrawal_codes', function (Blueprint $table) {
            $table->dropColumn('id_failures');
        });
    }
};
