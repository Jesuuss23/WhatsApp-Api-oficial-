<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('automation_id')->constrained('automations')->onDelete('cascade');
            $table->integer('step_order')->default(1);
            $table->text('message_text')->nullable();
            $table->string('template_name')->nullable();
            $table->string('language', 2)->default('es');
            $table->integer('delay_minutes')->default(0);
            $table->boolean('use_ia_for_message')->default(false);
            $table->text('ia_prompt')->nullable();
            $table->integer('ia_window_messages')->nullable();
            $table->string('attachment_path')->nullable();
            $table->boolean('stop_on_response')->default(true);
            $table->timestamps();
        });

        // Migrar datos existentes: cada automatización se convierte en un paso 1
        $automations = DB::table('automations')->get();
        foreach ($automations as $automation) {
            DB::table('automation_steps')->insert([
                'automation_id'        => $automation->id,
                'step_order'           => 1,
                'message_text'         => $automation->message_text,
                'template_name'        => $automation->template_name,
                'language'             => $automation->language,
                'delay_minutes'        => $automation->delay_minutes,
                'use_ia_for_message'   => $automation->use_ia_for_message,
                'ia_prompt'            => $automation->ia_prompt ?? null,
                'ia_window_messages'   => $automation->ia_window_messages,
                'attachment_path'      => $automation->attachment_path,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
        }

        // Eliminar columnas antiguas de automations
        Schema::table('automations', function (Blueprint $table) {
            $table->dropColumn([
                'message_text',
                'template_name',
                'language',
                'delay_minutes',
                'use_ia_for_message',
                'ia_window_messages',
                'attachment_path',
                'ia_prompt'
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('automations', function (Blueprint $table) {
            $table->text('message_text')->nullable();
            $table->string('template_name')->nullable();
            $table->string('language', 2)->default('es');
            $table->integer('delay_minutes')->default(0);
            $table->boolean('use_ia_for_message')->default(false);
            $table->text('ia_prompt')->nullable();
            $table->integer('ia_window_messages')->nullable();
            $table->string('attachment_path')->nullable();
        });

        // Migrar de vuelta (solo el paso 1)
        $steps = DB::table('automation_steps')->where('step_order', 1)->get();
        foreach ($steps as $step) {
            DB::table('automations')->where('id', $step->automation_id)->update([
                'message_text'      => $step->message_text,
                'template_name'     => $step->template_name,
                'language'          => $step->language,
                'delay_minutes'     => $step->delay_minutes,
                'use_ia_for_message'=> $step->use_ia_for_message,
                'ia_prompt'         => $step->ia_prompt,
                'ia_window_messages'=> $step->ia_window_messages,
                'attachment_path'   => $step->attachment_path,
            ]);
        }

        Schema::dropIfExists('automation_steps');
    }
};