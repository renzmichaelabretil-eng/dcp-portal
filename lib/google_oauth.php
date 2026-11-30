<?php
declare(strict_types=1);

function schoolGoogleConfig(): array
{
    $file=__DIR__.'/../config/google_oauth.php';
    $config=is_file($file)?(array)require $file:[];
    return [
        'client_id'=>trim((string)($config['client_id']??getenv('DCP_GOOGLE_CLIENT_ID')?:'')),
        'client_secret'=>trim((string)($config['client_secret']??getenv('DCP_GOOGLE_CLIENT_SECRET')?:'')),
    ];
}

function schoolGoogleConfigured(): bool
{
    $config=schoolGoogleConfig();
    return $config['client_id']!==''&&$config['client_secret']!==''&&!str_starts_with($config['client_id'],'YOUR_')&&!str_starts_with($config['client_secret'],'YOUR_');
}

function schoolGoogleRedirectUri(): string
{
    return schoolPortalBaseUrl().'/school-google-callback.php';
}

function schoolGoogleAuthorizationUrl(): string
{
    $config=schoolGoogleConfig();
    if(!schoolGoogleConfigured()){throw new RuntimeException('Google sign-in has not been configured by the ICT administrator.');}
    $state=bin2hex(random_bytes(24));
    $_SESSION['school_google_oauth_state']=$state;
    $_SESSION['school_google_oauth_started_at']=time();
    return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
        'client_id'=>$config['client_id'],'redirect_uri'=>schoolGoogleRedirectUri(),'response_type'=>'code',
        'scope'=>'openid email profile','state'=>$state,'hd'=>'deped.gov.ph','prompt'=>'select_account',
    ],'','&',PHP_QUERY_RFC3986);
}

function schoolGoogleHttp(string $url, array $options=[]): array
{
    if(!function_exists('curl_init')){throw new RuntimeException('The PHP cURL extension is required for Google sign-in.');}
    $curl=curl_init($url);
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HTTPHEADER=>$options['headers']??[]]);
    if(isset($options['form'])){curl_setopt($curl,CURLOPT_POST,true);curl_setopt($curl,CURLOPT_POSTFIELDS,http_build_query($options['form'],'','&',PHP_QUERY_RFC3986));}
    $body=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$error=curl_error($curl);curl_close($curl);
    if($body===false||$status<200||$status>=300){throw new RuntimeException('Google authentication request failed'.($error!==''?': '.$error:'.'));}
    $decoded=json_decode((string)$body,true);
    if(!is_array($decoded)){throw new RuntimeException('Google returned an invalid authentication response.');}
    return $decoded;
}

function schoolGoogleCallbackUser(): array
{
    $state=(string)($_GET['state']??'');$expected=(string)($_SESSION['school_google_oauth_state']??'');$started=(int)($_SESSION['school_google_oauth_started_at']??0);
    unset($_SESSION['school_google_oauth_state'],$_SESSION['school_google_oauth_started_at']);
    if($state===''||$expected===''||!hash_equals($expected,$state)||$started<time()-600){throw new RuntimeException('Google sign-in expired or could not be verified. Please try again.');}
    if(isset($_GET['error'])){throw new RuntimeException('Google sign-in was cancelled or denied.');}
    $code=trim((string)($_GET['code']??''));if($code===''){throw new RuntimeException('Google did not return an authorization code.');}
    $config=schoolGoogleConfig();
    $token=schoolGoogleHttp('https://oauth2.googleapis.com/token',['form'=>[
        'code'=>$code,'client_id'=>$config['client_id'],'client_secret'=>$config['client_secret'],
        'redirect_uri'=>schoolGoogleRedirectUri(),'grant_type'=>'authorization_code',
    ]]);
    $accessToken=(string)($token['access_token']??'');if($accessToken===''){throw new RuntimeException('Google did not return an access token.');}
    return schoolGoogleHttp('https://openidconnect.googleapis.com/v1/userinfo',['headers'=>['Authorization: Bearer '.$accessToken]]);
}
