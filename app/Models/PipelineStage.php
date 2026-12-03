<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class PipelineStage extends Model { protected $fillable=['org_id','name','color','position','is_default']; protected $casts=['is_default'=>'boolean']; }
