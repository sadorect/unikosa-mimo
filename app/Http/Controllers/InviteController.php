<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\MemberMail;
use Illuminate\Http\Request;

/** A member's personal link: remembers who invited the visitor, then opens sign-up in the inviter's set. */
class InviteController extends Controller
{
    public function join(Request $request, string $code)
    {
        $inviter = User::where('invite_code', $code)->first();

        if ($inviter && MemberMail::isActiveAccount($inviter)) {
            $request->session()->put('invited_by', $inviter->id);
        } else {
            $inviter = null;
        }

        if ($request->user()) {
            return redirect('/dashboard');
        }

        return redirect()->route('register', $inviter?->graduating_set_id ? ['set' => $inviter->graduating_set_id] : []);
    }

    /** The member who invited this visitor, if their link was followed in this session. */
    public static function inviterFor(Request $request): ?User
    {
        $id = $request->hasSession() ? $request->session()->get('invited_by') : null;
        $inviter = $id ? User::find($id) : null;

        return $inviter && MemberMail::isActiveAccount($inviter) ? $inviter : null;
    }
}
