<?php
header('Content-Type: text/plain; charset=utf-8');
foreach (['https://energia.serviciosmin.gob.es/ServiciosRestCarburantes/PreciosCarburantes/EstacionesTerrestres/FiltroProvincia/08',
          'https://sedeaplicaciones.minetur.gob.es/ServiciosRESTCarburantes/PreciosCarburantes/EstacionesTerrestres/FiltroProvincia/08',
          'https://www.google.com/'] as $u) {
  $ch = curl_init($u);
  curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>30, CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_ENCODING=>'', CURLOPT_HTTPHEADER=>['Accept: application/json'], CURLOPT_USERAGENT=>'Mozilla/5.0 (dashcams.es)', CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4]);
  $t = microtime(true); $r = curl_exec($ch);
  echo $u, "\n  code=", curl_getinfo($ch, CURLINFO_HTTP_CODE), " err=", curl_error($ch), " bytes=", is_string($r)?strlen($r):0, " t=", round(microtime(true)-$t,2), " ip=", curl_getinfo($ch, CURLINFO_PRIMARY_IP), "\n";
  curl_close($ch);
}
echo 'dns: ', json_encode(@dns_get_record('energia.serviciosmin.gob.es', DNS_A|DNS_AAAA|DNS_CNAME)), "\n";
echo "server ip: ", $_SERVER['SERVER_ADDR'] ?? '?', "\nmemory_limit: ", ini_get('memory_limit'), "\nmax_execution_time: ", ini_get('max_execution_time'), "\n";
