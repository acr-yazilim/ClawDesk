<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class Machine extends Model
{
    protected $fillable = ["name","ssh_alias","os_type","antigravity_path","project_dir","status","last_heartbeat"];
    protected $casts = ["last_heartbeat" => "datetime"];
}
