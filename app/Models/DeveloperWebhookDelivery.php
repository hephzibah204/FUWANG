<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class DeveloperWebhookDelivery extends Model {
 protected $fillable=['endpoint_id','user_id','event_id','event_type','payload','status','attempts','response_code','next_retry_at','delivered_at'];
 protected $casts=['payload'=>'array','next_retry_at'=>'datetime','delivered_at'=>'datetime'];
 public function endpoint(){return $this->belongsTo(DeveloperWebhookEndpoint::class,'endpoint_id');}
}
