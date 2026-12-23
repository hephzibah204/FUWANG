<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DeveloperWebhookEndpoint extends Model {
 protected $fillable=['user_id','url','secret_encrypted','events','is_active','last_delivered_at'];
 protected $casts=['events'=>'array','is_active'=>'boolean','last_delivered_at'=>'datetime'];
 protected $hidden=['secret_encrypted'];
 public function user(){return $this->belongsTo(User::class);}
 public function deliveries(){return $this->hasMany(DeveloperWebhookDelivery::class,'endpoint_id');}
}
