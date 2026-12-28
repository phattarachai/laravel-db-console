<?php

declare(strict_types=1);

return [

    'empty' => 'ยังไม่มีคำสั่ง',
    'single_statement' => 'อนุญาตครั้งละ 1 คำสั่ง',
    'must_start' => 'ต้องขึ้นต้นด้วย SELECT',
    'blocked' => 'บล็อก :keyword ไม่อนุญาตบนทุกการเชื่อมต่อ',
    'read_only' => ':keyword ต้องใช้การเชื่อมต่อที่เขียนได้ การเชื่อมต่อนี้อ่านได้เท่านั้น',
    'unsupported' => 'ไม่รองรับ :keyword',
    'select_into' => 'บล็อก :keyword … INTO คำสั่งอ่านเขียนลงตาราง ไฟล์ หรือตัวแปรไม่ได้',
    'blocked_function' => 'บล็อก :function() เพราะทำงานนอกทรานแซกชัน',
    'open_transaction' => 'การเชื่อมต่ออยู่ในทรานแซกชันอยู่แล้ว จึงบังคับให้อ่านอย่างเดียวไม่ได้',
    'failed' => 'รันคำสั่งไม่สำเร็จ',
    'unreachable' => 'เชื่อมต่อฐานข้อมูล :database ไม่ได้',

    'hidden_table' => 'ตาราง :table ถูกซ่อนไว้',
    'unknown_table' => 'ไม่พบตาราง :table',
    'unknown_schema' => 'สคีมา :schema ไม่ได้เปิดให้เข้าถึง',

    'read_only_row' => 'การเชื่อมต่อนี้อ่านได้เท่านั้น แก้ข้อมูลไม่ได้',
    'no_primary_key' => 'ตารางนี้ไม่มี primary key จึงแก้ข้อมูลไม่ได้',
    'pk_mismatch' => 'primary key ที่ส่งมาไม่ตรงกับตารางนี้',
    'unknown_column' => 'ไม่พบคอลัมน์ :column',
    'masked_column' => 'คอลัมน์ :column ถูกปิดค่าไว้ เขียนทับไม่ได้',
    'unknown_operator' => ':operator ไม่ใช่เงื่อนไขที่ใช้กรองได้',
    'invalid_filter_value' => 'ค่าที่ใช้กรองไม่ถูกต้อง',
    'affected_not_one' => 'ต้องกระทบ 1 แถวเท่านั้น แต่ตรงกับ :count แถว จึงยกเลิกการเปลี่ยนแปลง',

    'share_disabled' => 'ปิดการแชร์ลิงก์ไว้',

    'confirm_required' => 'ต้องยืนยันก่อนรันคำสั่งนี้',
    'confirm_invalid' => 'การยืนยันหมดอายุหรือไม่ตรงกับคำสั่งเดิม กรุณายืนยันอีกครั้ง',

];
