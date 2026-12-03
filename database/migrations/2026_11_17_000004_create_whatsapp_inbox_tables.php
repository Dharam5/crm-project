<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  Schema::table('organizations', function(Blueprint $t){ if(!Schema::hasColumn('organizations','whatsapp_config')) $t->longText('whatsapp_config')->nullable(); });
  Schema::create('whatsapp_conversations', function(Blueprint $t){
   $t->id(); $t->foreignId('org_id')->constrained('organizations')->cascadeOnDelete(); $t->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
   $t->string('wa_id',40); $t->string('customer_name')->nullable(); $t->string('status')->default('open'); $t->string('assigned_to')->nullable();
   $t->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete(); $t->timestamp('last_message_at')->nullable(); $t->timestamp('last_customer_message_at')->nullable();
   $t->unsignedInteger('unread_count')->default(0); $t->boolean('ai_enabled')->default(false); $t->boolean('customer_opted_in')->default(false); $t->timestamp('opted_in_at')->nullable();
   $t->timestamps(); $t->unique(['org_id','wa_id']); $t->index(['org_id','status','last_message_at']); $t->index(['org_id','assigned_user_id']);
  });
  Schema::create('whatsapp_messages', function(Blueprint $t){
   $t->id(); $t->foreignId('org_id')->constrained('organizations')->cascadeOnDelete(); $t->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete();
   $t->string('wamid')->nullable()->unique(); $t->string('direction',12); $t->string('type',30)->default('text'); $t->longText('body')->nullable(); $t->string('media_id')->nullable(); $t->text('media_url')->nullable(); $t->string('mime_type')->nullable(); $t->string('file_name')->nullable();
   $t->string('status',24)->default('received'); $t->string('template_name')->nullable(); $t->string('error_code')->nullable(); $t->text('error_message')->nullable(); $t->json('raw_payload')->nullable(); $t->timestamp('sent_at')->nullable(); $t->timestamp('delivered_at')->nullable(); $t->timestamp('read_at')->nullable(); $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete(); $t->timestamps();
   $t->index(['org_id','created_at']); $t->index(['conversation_id','created_at']); $t->index(['org_id','status']);
  });
  Schema::create('whatsapp_message_templates', function(Blueprint $t){ $t->id(); $t->foreignId('org_id')->constrained('organizations')->cascadeOnDelete(); $t->string('name'); $t->string('language')->default('en'); $t->string('category')->nullable(); $t->string('status')->default('unknown'); $t->json('components')->nullable(); $t->timestamps(); $t->unique(['org_id','name','language']); });
  Schema::create('whatsapp_internal_notes', function(Blueprint $t){ $t->id(); $t->foreignId('org_id')->constrained('organizations')->cascadeOnDelete(); $t->foreignId('conversation_id')->constrained('whatsapp_conversations')->cascadeOnDelete(); $t->foreignId('user_id')->constrained('users')->cascadeOnDelete(); $t->text('body'); $t->timestamps(); $t->index(['conversation_id','created_at']); });
 }
 public function down(): void { Schema::dropIfExists('whatsapp_internal_notes'); Schema::dropIfExists('whatsapp_message_templates'); Schema::dropIfExists('whatsapp_messages'); Schema::dropIfExists('whatsapp_conversations'); if(Schema::hasColumn('organizations','whatsapp_config')) Schema::table('organizations',fn(Blueprint $t)=>$t->dropColumn('whatsapp_config')); }
};
