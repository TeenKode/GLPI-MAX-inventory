<?php
namespace GlpiPlugin\Maxinventory;

// Deliberately not a RuntimeException/DomainException: ordinary recognition
// failure handlers must not swallow cancellation.
final class PhotoCancelled extends \Exception {}

final class PhotoProgress
{
    private static ?\Closure $hook=null;
    public static function set(?\Closure $hook): void { self::$hook=$hook; }
    public static function tick(string $stage): void
    {
        if(self::$hook!==null){(self::$hook)($stage);}
    }

    // Run the existing GNU timeout as a real process (not an intermediate shell).
    // TERM to timeout is forwarded to its child; close and reap in all paths.
    public static function execute(array $command,array &$out,int &$status,string $stage): void
    {
        $out=[];$status=-1;$pipes=[];$buffer='';
        $proc=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if(!is_resource($proc)){throw new \RuntimeException('Cannot start OCR process');}
        stream_set_blocking($pipes[1],false);
        try{
            while(true){
                self::tick($stage);
                $chunk=stream_get_contents($pipes[1]);
                if($chunk!==false){$buffer.=$chunk;}
                if(strlen($buffer)>4000000){throw new \RuntimeException('OCR output too large');}
                $info=proc_get_status($proc);
                if(!$info['running']){
                    $status=$info['exitcode'];
                    $buffer.=stream_get_contents($pipes[1])?:'';
                    break;
                }
                usleep(100000);
            }
        }finally{
            $info=proc_get_status($proc);
            if($info['running']){
                proc_terminate($proc,15);
                $deadline=microtime(true)+1.5;
                do{usleep(50000);$info=proc_get_status($proc);}while($info['running']&&microtime(true)<$deadline);
                if($info['running']){proc_terminate($proc,9);}
            }
            fclose($pipes[1]);$closed=proc_close($proc);
            if($status<0&&$closed>=0){$status=$closed;}
        }
        $out=preg_split('/\r?\n/',rtrim($buffer,"\r\n"))?:[];
    }

    public static function isCancel(array $update,string $user,string $payload): bool
    {
        $c=$update['callback']??[];
        return ($update['update_type']??'')==='message_callback'
            && ($update['message']['recipient']['chat_type']??'')==='dialog'
            && (string)($c['user']['user_id']??'')===$user
            && empty($c['user']['is_bot'])
            && ($c['payload']??'')===$payload
            && is_string($c['callback_id']??null)&&$c['callback_id']!=='';
    }
}
