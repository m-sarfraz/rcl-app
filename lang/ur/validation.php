<?php

/*
| Urdu validation messages for the public app screens (sign-up, login, polls,
| profile). Anything not listed falls back to English (APP_FALLBACK_LOCALE).
| Numbers stay in Western digits, as agreed for the app.
*/

return [
    'accepted'       => ':attribute قبول کرنا ضروری ہے۔',
    'array'          => ':attribute ایک فہرست ہونی چاہیے۔',
    'boolean'        => ':attribute ہاں یا نہیں ہونا چاہیے۔',
    'confirmed'      => ':attribute کی تصدیق میل نہیں کھاتی۔',
    'current_password' => 'موجودہ پاس ورڈ درست نہیں۔',
    'date'           => ':attribute درست تاریخ نہیں۔',
    'different'      => ':attribute اور :other مختلف ہونے چاہییں۔',
    'digits'         => ':attribute میں :digits ہندسے ہونے چاہییں۔',
    'email'          => ':attribute درست ای میل ایڈریس نہیں۔',
    'exists'         => 'منتخب :attribute موجود نہیں۔',
    'image'          => ':attribute تصویر ہونی چاہیے۔',
    'in'             => 'منتخب :attribute درست نہیں۔',
    'integer'        => ':attribute پورا عدد ہونا چاہیے۔',
    'max'            => [
        'array'   => ':attribute میں :max سے زیادہ چیزیں نہیں ہو سکتیں۔',
        'file'    => ':attribute :max کلو بائٹ سے بڑی نہیں ہو سکتی۔',
        'numeric' => ':attribute :max سے زیادہ نہیں ہو سکتا۔',
        'string'  => ':attribute :max حروف سے لمبا نہیں ہو سکتا۔',
    ],
    'mimes'          => ':attribute کی قسم :values میں سے ہونی چاہیے۔',
    'min'            => [
        'array'   => ':attribute میں کم از کم :min چیزیں ہونی چاہییں۔',
        'file'    => ':attribute کم از کم :min کلو بائٹ ہونی چاہیے۔',
        'numeric' => ':attribute کم از کم :min ہونا چاہیے۔',
        'string'  => ':attribute کم از کم :min حروف کا ہونا چاہیے۔',
    ],
    'numeric'        => ':attribute عدد ہونا چاہیے۔',
    'password'       => [
        'letters'       => ':attribute میں کم از کم ایک حرف ہونا چاہیے۔',
        'mixed'         => ':attribute میں چھوٹا اور بڑا حرف دونوں ہونے چاہییں۔',
        'numbers'       => ':attribute میں کم از کم ایک ہندسہ ہونا چاہیے۔',
        'symbols'       => ':attribute میں کم از کم ایک علامت ہونی چاہیے۔',
        'uncompromised' => 'یہ :attribute غیر محفوظ ہے، کوئی اور منتخب کریں۔',
    ],
    'regex'          => ':attribute کی شکل درست نہیں۔',
    'required'       => ':attribute ضروری ہے۔',
    'required_without' => ':values نہ ہونے کی صورت میں :attribute ضروری ہے۔',
    'same'           => ':attribute اور :other ایک جیسے ہونے چاہییں۔',
    'size'           => [
        'string' => ':attribute :size حروف کا ہونا چاہیے۔',
    ],
    'string'         => ':attribute متن ہونا چاہیے۔',
    'unique'         => 'یہ :attribute پہلے سے استعمال میں ہے۔',

    'attributes' => [
        'name'                  => 'نام',
        'phone'                 => 'فون نمبر',
        'email'                 => 'ای میل',
        'login'                 => 'فون یا ای میل',
        'password'              => 'پاس ورڈ',
        'password_confirmation' => 'پاس ورڈ کی تصدیق',
        'current_password'      => 'موجودہ پاس ورڈ',
        'code'                  => 'کوڈ',
        'option_id'             => 'انتخاب',
        'locale'                => 'زبان',
    ],
];
