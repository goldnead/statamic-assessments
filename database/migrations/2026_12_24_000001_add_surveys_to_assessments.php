<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Surveys: open questions, no result level, a permission to quote, and links
 * that ask one person (or one group) once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessments', function (Blueprint $table) {
            $table->string('kind', 20)->default('assessment')->after('title');
        });

        Schema::table('assessment_questions', function (Blueprint $table) {
            // Read for open questions only; a skipped choice would count as zero.
            $table->boolean('required')->default(true)->after('type');
            $table->boolean('quotable')->default(false)->after('required');
        });

        Schema::create('assessment_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assessment_id')->constrained('assessments')->cascadeOnDelete();
            $table->unsignedBigInteger('brand_id')->index();
            // What the person is asked about: one package, one workshop.
            $table->string('reference', 191);
            $table->string('label', 191)->nullable();
            // Without an address the link is shared and takes many answers.
            $table->string('email', 191)->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->string('token', 64)->unique();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('created_at')->nullable();

            // At most one request per package or workshop, enforced here.
            $table->unique(['assessment_id', 'reference']);
        });

        Schema::table('assessment_responses', function (Blueprint $table) {
            $table->string('email', 191)->nullable()->change();
            $table->unsignedBigInteger('invitation_id')->nullable()->index()->after('brand_id');
            // The wording that was agreed to, as it read at the time.
            $table->text('quote_text')->nullable();
            $table->timestamp('quote_consent_at')->nullable();
            $table->timestamp('quote_revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        // Without `kind` a survey would stay online as a questionnaire with a
        // score and no level.
        DB::table('assessments')->where('kind', 'survey')->update(['published' => false]);

        // `email` stays nullable: answers without an address may exist by now.
        Schema::table('assessment_responses', function (Blueprint $table) {
            $table->dropIndex(['invitation_id']);
            $table->dropColumn(['invitation_id', 'quote_text', 'quote_consent_at', 'quote_revoked_at']);
        });

        Schema::dropIfExists('assessment_invitations');

        Schema::table('assessment_questions', function (Blueprint $table) {
            $table->dropColumn(['required', 'quotable']);
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};
