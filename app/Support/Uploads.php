<?php

namespace App\Support;

/**
 * Tipos de archivo aceptados en las subidas del panel.
 *
 * Se excluyen a propósito HTML, SVG, scripts y ejecutables: los archivos se
 * sirven desde /storage y un tipo peligroso permitiría XSS o ejecución de código.
 */
class Uploads
{
    public const MIMES = 'mimes:jpg,jpeg,png,gif,webp,heic,'
        .'mp4,3gp,mov,qt,webm,mkv,avi,'
        .'mp3,ogg,oga,opus,weba,m4a,aac,amr,wav,'
        .'pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip,rar';
}
