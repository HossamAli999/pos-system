<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
    */

    use SendsPasswordResetEmails;

    /**
     * The same answer whether or not the email belongs to a user (or a link
     * was sent to it a minute ago): otherwise this public page tells anyone
     * which emails have an account. A real problem with sending (mail not set
     * up) is logged.
     */
    public function sendResetLinkEmail(Request $request)
    {
        $this->validateEmail($request);

        try {
            $response = $this->broker()->sendResetLink($this->credentials($request));
        } catch (\Throwable $e) {
            // mail not set up or not reachable: a page error would tell that the
            // email has an account (only those reach the sending), so the same answer
            \Log::error('Password reset mail failed: '.$e->getMessage());
            $response = Password::RESET_LINK_SENT;
        }

        return $response == Password::RESET_LINK_SENT
            ? $this->sendResetLinkResponse($request, $response)
            : $this->sendResetLinkFailedResponse($request, $response);
    }

    protected function sendResetLinkFailedResponse(Request $request, $response)
    {
        if (! in_array($response, [Password::INVALID_USER, Password::RESET_THROTTLED], true)) {
            \Log::warning('Password reset link not sent: '.$response);
        }

        return $this->sendResetLinkResponse($request, Password::RESET_LINK_SENT);
    }
}
