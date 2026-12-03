<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Organization extends Model {
 protected $fillable=['name','slug','branding','meta_config','meta_page_id','dograh_config','whatsapp_config','call_mode','is_active'];
 protected $casts=['branding'=>'array','meta_config'=>'encrypted:array','dograh_config'=>'encrypted:array','whatsapp_config'=>'encrypted:array','is_active'=>'boolean'];
 public function users(): HasMany { return $this->hasMany(User::class,'org_id'); }
 public function leads(): HasMany { return $this->hasMany(Lead::class,'org_id'); }
 public function calls(): HasMany { return $this->hasMany(CrmCall::class,'org_id'); }
 public function whatsappConversations(): HasMany { return $this->hasMany(WhatsappConversation::class,'org_id'); }
 public function pipelineStages(): HasMany { return $this->hasMany(PipelineStage::class,'org_id')->orderBy('position'); }
}
