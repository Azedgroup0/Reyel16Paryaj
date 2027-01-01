<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Retrait cash (V2-H13, spec § 2.5, décidé le 23/12) : le joueur choisit à la demande la pièce avec laquelle il
| retirera l'argent (passeport, permis de conduire ou CIN) et en donne le numéro.
| - pos_withdrawal_codes : type de pièce, empreinte du numéro (HMAC-SHA256 avec POS_CODE_KEY, jamais le numéro en
|   clair) et ses 4 derniers caractères ; le code chiffré avec la clé de l'application, pour que le joueur seul le
|   revoie dans « Mes retraits » tant que le retrait attend. Colonnes vides pour les codes déjà créés.
| - pos_player_id_documents : numéro verrouillé par type de pièce, au premier retrait cash payé avec ce type (écrit au
|   paiement, lot 2) ; au plus un par joueur et par type. Changé seulement par le Super Admin (lot 3).
| Ajouts seulement : aucune donnée existante modifiée, aucune suppression en cascade.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_withdrawal_codes', function (Blueprint $table) {
            $table->text('code_encrypted')->nullable();
            $table->string('id_type', 20)->nullable();
            $table->char('id_number_hash', 64)->nullable();
            $table->string('id_number_last4', 4)->nullable();
        });

        Schema::create('pos_player_id_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('id_type', 20);
            $table->char('id_number_hash', 64);
            $table->string('id_number_last4', 4);
            // Retrait cash payé qui a verrouillé ce numéro.
            $table->foreignId('locked_by_transaction_id')->nullable()->constrained('payment_transactions')->restrictOnDelete();
            $table->timestamp('locked_at');
            $table->timestamps();

            $table->unique(['user_id', 'id_type']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE pos_withdrawal_codes
                    ADD CONSTRAINT pos_withdrawal_codes_id_type CHECK (id_type IS NULL OR id_type IN ('passport', 'driving_licence', 'cin')),
                    ADD CONSTRAINT pos_withdrawal_codes_id_hash_format CHECK (id_number_hash IS NULL OR id_number_hash ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT pos_withdrawal_codes_id_together CHECK (
                        (id_type IS NULL AND id_number_hash IS NULL AND id_number_last4 IS NULL)
                        OR (id_type IS NOT NULL AND id_number_hash IS NOT NULL AND id_number_last4 IS NOT NULL)
                    )
            SQL);
            DB::statement(<<<'SQL'
                ALTER TABLE pos_player_id_documents
                    ADD CONSTRAINT pos_player_id_documents_type CHECK (id_type IN ('passport', 'driving_licence', 'cin')),
                    ADD CONSTRAINT pos_player_id_documents_hash_format CHECK (id_number_hash ~ '^[0-9a-f]{64}$'),
                    ADD CONSTRAINT pos_player_id_documents_last4_format CHECK (id_number_last4 ~ '^[0-9A-Z]{4}$')
            SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_player_id_documents');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE pos_withdrawal_codes DROP CONSTRAINT IF EXISTS pos_withdrawal_codes_id_type, DROP CONSTRAINT IF EXISTS pos_withdrawal_codes_id_hash_format, DROP CONSTRAINT IF EXISTS pos_withdrawal_codes_id_together');
        }
        Schema::table('pos_withdrawal_codes', function (Blueprint $table) {
            $table->dropColumn(['code_encrypted', 'id_type', 'id_number_hash', 'id_number_last4']);
        });
    }
};
