<?php
namespace IcctChat;

/** Local checks only: no attachment contents are submitted to an external service. */
final class AttachmentSafety
{
    public static function inspect(array $file): array
    {
        $content=$file['content'];$hash=hash('sha256',$content);
        if (strlen($content)!==(int)$file['size'] || !hash_equals((string)$file['sha256'],$hash)) throw new \RuntimeException('File integrity check failed. Preview and download are blocked.');
        $extension=strtolower(pathinfo($file['filename'],PATHINFO_EXTENSION));
        $types=[
            'png'=>['image/png'],'jpg'=>['image/jpeg'],'jpeg'=>['image/jpeg'],'gif'=>['image/gif'],'webp'=>['image/webp'],
            'txt'=>['text/plain'],'log'=>['text/plain'],'csv'=>['text/plain','text/csv'],'md'=>['text/plain'],
            'json'=>['application/json','text/plain'],'yaml'=>['text/plain'],'yml'=>['text/plain'],
            'pdf'=>['application/pdf'],
            'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
            'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],
            'pptx'=>['application/vnd.openxmlformats-officedocument.presentationml.presentation','application/zip'],
        ];
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (!isset($types[$extension]) || !in_array($mime,$types[$extension],true)) throw new \RuntimeException('File blocked: unsupported file type or contents do not match the filename.');
        return ['filename'=>$file['filename'],'size'=>(int)$file['size'],'mime'=>$mime,'sha256'=>$hash,
            'kind'=>str_starts_with($mime,'image/')?'image':(in_array($extension,['txt','log','csv','md','json','yaml','yml'],true)?'text':'metadata')];
    }
    public static function preview(array $file,array $checked): array
    {
        if ($checked['kind']==='image') {
            $size=@getimagesizefromstring($file['content']);
            if (!$size || $size[0]<1 || $size[1]<1 || $size[0]*$size[1]>8000000) {
                $checked['kind']='metadata';$checked['preview_note']='This image is too large for an inline preview.';return $checked;
            }
            $source=@imagecreatefromstring($file['content']);
            if (!$source) throw new \RuntimeException('Image decoding failed. Preview and download are blocked.');
            try {
                // Re-encode pixels to strip original metadata and non-image payloads.
                ob_start();$ok=imagepng($source);$png=ob_get_clean();
                if(!$ok)throw new \RuntimeException('Image preview could not be generated.');
                $checked['image']='data:image/png;base64,'.base64_encode($png);
            } finally { imagedestroy($source); }
        } elseif ($checked['kind']==='text') {
            if (!preg_match('//u',$file['content']) || str_contains($file['content'],"\0")) throw new \RuntimeException('File blocked: invalid text content.');
            $checked['text']=mb_strcut($file['content'],0,65536,'UTF-8');
            $checked['truncated']=strlen($file['content'])>65536;
        } else $checked['preview_note']='Inline preview is unavailable for this file type. Review the file details before downloading.';
        return $checked;
    }
}
