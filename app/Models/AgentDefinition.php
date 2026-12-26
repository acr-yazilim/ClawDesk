<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class AgentDefinition extends Model
{
    protected $fillable = ["slug","name","description","can_assign_to","skill_path"];
    protected $casts = ["can_assign_to" => "array"];
}
