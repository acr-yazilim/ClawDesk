<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class TodoComment extends Model
{
    protected $fillable = ["todo_id","body","author"];
    public function todo() { return $this->belongsTo(Todo::class); }
}
