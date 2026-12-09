<?php

return [
    'url'              => env('SAP_URL', 'https://bomba-food-sas-6lz9tg16.it-cpi034-rt.cfapps.us10-002.hana.ondemand.com/http/Purchase_Order_test/PurchaseOrder'),
    'mm_url'           => env('SAP_MM_URL', 'https://bomba-food-sas-6lz9tg16.it-cpi034-rt.cfapps.us10-002.hana.ondemand.com/http/Material_Document_test/A_MaterialDocumentHeader'),
    // Si es false, el embed no registra el ingreso solo: queda pendiente y se envía desde el detalle del documento
    'ingreso_automatico' => env('SAP_INGRESO_AUTOMATICO', true),
    // Si es false, la diferencia entre cantidad y recibido no se procesa sola: se lanza desde el detalle del documento
    'diferencia_automatica' => env('SAP_DIFERENCIA_AUTOMATICA', true),
    'token'            => env('SAP_TOKEN', 'c2ItZmM5ODQzZTctYjZjMS00ZTJhLWFjMzQtOGYyZGM3ZWZjYTYzIWI0MzIxNTJ8aXQtcnQtYm9tYmEtZm9vZC1zYXMtNmx6OXRnMTYhYjQxMDMzNDpkNWM0NzcwYS00MTRmLTRkYWQtYjZiZi0yZmZlMmE4M2Q2MTIkSzNBa3pOS0F6N19YeUh5ei14blhzeG9ZRTNjQjhqM2tYY3BxbndTU193QT0='),
    'purchasing_org'   => env('SAP_PURCHASING_ORG', '4810'),
    'purchasing_group' => env('SAP_PURCHASING_GROUP', '002'),
    'currency'         => env('SAP_CURRENCY', 'COP'),
    'payment_terms'    => env('SAP_PAYMENT_TERMS', 'NT00'),
    'company_code'     => env('SAP_COMPANY_CODE', '4810'),
    'cost_center'      => env('SAP_COST_CENTER', '4810V00055'),
];
