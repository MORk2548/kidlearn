# KidLearn

KidLearn เป็นเว็บการเรียนรู้สำหรับนักเรียน ครู ผู้ปกครอง และผู้ดูแลระบบ โดยโปรเจกต์นี้ใช้หน้าเว็บแบบ HTML/CSS/JavaScript และ backend PHP + MySQL

## บัญชีทดลอง
- นักเรียน
  User: student01
  password: password
- ครู
  User: teacher01
  password: password
- ผู้ปกครอง
  User: parent01
  password: password
- เจ้าหน้าที่
  User: officer01
  password: password

## โครงสร้างไฟล์สำคัญ

### หน้าเว็บหลัก

- `index.html`
  หน้าล็อกอิน
- `register.html`
  หน้าสมัครสมาชิก
- `app.html`
  หน้าแอปหลักหลังล็อกอิน
- `style.css`
  CSS รวมของทั้งระบบ

### JavaScript

- `js/api.js`
  จุดรวมการเรียก API ไป `api/backend.php`
- `js/teacher.js`
  dashboard ครู
- `js/router.js`
  สลับหน้าในแอป
- `js/auth.js`
  ล็อกอิน/เซสชัน
- `js/data.js`
  ข้อมูล static/fallback เช่น รายวิชา
- `js/admin.js`, `js/officer.js`, `js/executive.js`
  dashboard ตามบทบาท

### Backend / Database

- `api/backend.php`
  API หลักทั้งหมดของระบบ
- `database.sql`
  ฐานข้อมูลทั้งหมดในไฟล์เดียว: schema, ข้อมูลตั้งต้น, บัญชีทดลอง และ bucket ของ Supabase Storage รันใน SQL Editor ของ Supabase ได้ทั้งตอนติดตั้งใหม่และตอนอัปเดตฐานข้อมูลเดิม ทุกคำสั่งรันซ้ำได้
- `api/kidlearn_patch_*.sql` (4 ไฟล์)
  `backend.php` อ่านไฟล์เหล่านี้เองตอนทำงาน เพื่อเพิ่มตารางหรือคอลัมน์ที่ฐานข้อมูลยังไม่มี เนื้อหาเดียวกันอยู่ใน `database.sql` แล้ว

### เนื้อหาและไฟล์ช่วยงาน

- `images/`
  รูปภาพตัวอย่าง

## ไฟล์ที่สำคัญมาก

ถ้าจะอ่านระบบให้เร็วที่สุด ให้เริ่มจาก 3 ไฟล์นี้ก่อน

1. `api/backend.php`
2. `js/teacher.js`
3. `database.sql`

## ไฟล์ที่รวมกันได้ในอนาคต

อันนี้เป็นข้อเสนอสำหรับจัดระเบียบรอบถัดไป ยังไม่จำเป็นต้องรีบทำในรอบนี้

- `js/admin.js`, `js/officer.js`, `js/executive.js`
  รวมเป็นโฟลเดอร์ `js/roles/` หรือใช้ helper กลางร่วมกันได้ เพราะเป็น dashboard role-based คล้ายกัน

## ไฟล์ที่ไม่ควรขึ้น GitHub

ควร ignore หรือไม่ควร commit ไฟล์ประเภทนี้

- ไฟล์ `.env` และ `.env.*`
- log, temp, backup เช่น `*.log`, `*.tmp`, `*.bak`
- ไฟล์ IDE เช่น `.vscode/`, `.idea/`
- ไฟล์ SQL dump ที่เกิดจากการ backup จริง
  อย่าเอาขึ้น GitHub ถ้ามีข้อมูลผู้ใช้หรือคะแนนจริง
- รูป/ไฟล์สื่อที่มีลิขสิทธิ์หรือข้อมูลส่วนตัว
  ให้แยกเก็บนอก repo

## `.gitignore`

โปรเจกต์มี `.gitignore` แล้วสำหรับของที่ควรเป็น local เช่น backup, log, `.env` และไฟล์จาก editor

## วิธีรันแบบย่อ

```bash
docker compose up -d
```

จากนั้นเปิด

- เว็บ: `http://localhost:8080`
- phpMyAdmin: `http://localhost:8081`

## หมายเหตุการพัฒนาต่อ

- ถ้าจะต่อยอดระบบอัปโหลดรูปจริง ควรแยกไปเก็บไฟล์ใน `uploads/` หรือ object storage แทนการเก็บ base64 ยาว ๆ ในฐานข้อมูล
- ถ้าจะ refactor ใหญ่ แนะนำแยก `backend.php` เป็นหลายไฟล์ตาม domain เช่น auth, scores, reports
