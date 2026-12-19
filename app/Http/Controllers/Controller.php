<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    protected $statusCode;

    public function getStatusCode()
    {
        return $this->statusCode;
    }

    public function setStatusCode($statusCode)
    {
        $this->statusCode = $statusCode;

        return $this;
    }

    public function respondWithError($message = null)
    {
        return response()->json(
            ['success' => false, 'msg' => $message]
        );
    }

    /**
     * Returns a Unauthorized response.
     *
     * @param  string  $message
     * @return \Illuminate\Http\Response
     */
    public function respondUnauthorized($message = 'Unauthorized action.')
    {
        return $this->setStatusCode(403)
            ->respondWithError($message);
    }

    /**
     * Returns a went wrong response.
     *
     * @param  object  $exception = null
     * @return \Illuminate\Http\Response
     */
    public function respondWentWrong($exception = null)
    {
        //If debug is enabled then send exception message
        $message = (config('app.debug') && is_object($exception)) ? 'File:'.$exception->getFile().'Line:'.$exception->getLine().'Message:'.$exception->getMessage() : __('messages.something_went_wrong');

        //TODO: show exception error message when error is enabled.
        return $this->setStatusCode(200)
            ->respondWithError($message);
    }

    /**
     * Returns a 200 response.
     *
     * @param  object  $message = null
     * @return \Illuminate\Http\Response
     */
    public function respondSuccess($message = null, $additional_data = [])
    {
        $message = is_null($message) ? __('lang_v.success') : $message;
        $data = ['success' => true, 'msg' => $message];

        if (! empty($additional_data)) {
            $data = array_merge($data, $additional_data);
        }

        return $this->respond($data);
    }

    /**
     * Returns a 200 response.
     *
     * @param  array  $data
     * @return \Illuminate\Http\Response
     */
    public function respond($data)
    {
        return response()->json($data);
    }

    /**
     * Returns new mpdf instance
     */
    public function getMpdf()
    {
        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'useSubstitutions' => true,
        ]);

        if (auth()->check() && in_array(auth()->user()->language, config('constants.langs_rtl'))) {
            $mpdf->SetDirectionality('rtl');
        }

        return $mpdf;
    }

    /**
     * Redirect to the previous page, or to $fallback when there is none or it
     * is this same page (opened from a bookmark or a new tab): back() would
     * then redirect to itself forever.
     */
    protected function backOr($fallback)
    {
        $previous = url()->previous();
        $here = request()->fullUrl();

        return redirect(empty($previous) || $previous === $here || $previous === url()->current() ? $fallback : $previous);
    }

    /**
     * Controllers are built before the middleware that sets the user's
     * language runs, so labels translated in a constructor come out in the
     * default language. A controller that needs translated option lists
     * builds them in localizedOptions(), which runs here, after the locale
     * is set.
     */
    public function callAction($method, $parameters)
    {
        if (method_exists($this, 'localizedOptions')) {
            $this->localizedOptions();
        }

        return parent::callAction($method, $parameters);
    }

    /**
     * What a failed action tells the user: the app's own checks speak for
     * themselves; anything else is logged and stays generic.
     */
    protected function userErrorMessage(\Throwable $e): string
    {
        // Carbon's parse errors are InvalidArgumentExceptions too, in English
        // and about formats: tell the user the date is not valid instead
        if ($e instanceof \Carbon\Exceptions\Exception) {
            return __('lang_v1.error_invalid_date');
        }
        if ($e instanceof \InvalidArgumentException
            || $e instanceof \App\Exceptions\CrossBusinessReferenceException
            || $e instanceof \App\Exceptions\PurchaseSellMismatch) {
            return $e->getMessage();
        }
        \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

        return __('messages.something_went_wrong');
    }
}
