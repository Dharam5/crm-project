<?php
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
class User extends Authenticatable {
 use Notifiable;
 protected $fillable=['org_id','name','email','password','role','call_mode','is_super_admin','permissions','invited_at','joined_at','profile_photo_path'];
 protected $hidden=['password','remember_token'];
 protected $casts=['email_verified_at'=>'datetime','password'=>'hashed','is_super_admin'=>'boolean','permissions'=>'array','invited_at'=>'datetime','joined_at'=>'datetime'];
 public function organization(){return $this->belongsTo(Organization::class,'org_id');}
 public function leads(){return $this->hasMany(Lead::class,'assigned_to');}
 public function effectiveCallMode(): string { return $this->call_mode ?: ($this->organization?->call_mode ?? 'manual'); }
}
