<?php
require '../../../inc/includes.php';
Session::checkLoginUser();
if (!Plugin::isPluginActive('mobilescan')) { http_response_code(403); exit; }
global $CFG_GLPI;
Html::redirect($CFG_GLPI['root_doc'] . '/plugins/mobilescan/app.html?v=0.8.2');
