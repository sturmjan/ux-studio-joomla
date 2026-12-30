<?php

\defined('_JEXEC') or die;

// $html is complete, already escaped markup built by the UX1 Studio AI Search renderer (see Renderer.php).
if (!empty($html)) {
    echo $html;
}
