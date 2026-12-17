<?php
namespace App;
class User extends \Illuminate\Foundation\Auth\User
{
    use \Laravel\Sanctum\HasApiTokens;
    protected $hidden = ["password"];
    protected $guarded = ["id"];
}
