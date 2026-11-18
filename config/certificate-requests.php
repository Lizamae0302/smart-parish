<?php
// config/certificate-requests.php
// Shared certificate request storage; no sacramental record is created automatically.

function ensure_certificate_requests(PDO $pdo): void {
 $pdo->exec("CREATE TABLE IF NOT EXISTS certificate_requests (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, reference_no VARCHAR(45) NOT NULL UNIQUE, user_id BIGINT UNSIGNED NOT NULL, category VARCHAR(25) NOT NULL, purpose VARCHAR(90) NOT NULL, copies TINYINT UNSIGNED NOT NULL, person_first VARCHAR(100) NOT NULL, person_middle VARCHAR(100) NULL, person_last VARCHAR(100) NOT NULL, event_date DATE NULL, sacrament_year SMALLINT UNSIGNED NULL, father_name VARCHAR(245) NULL, mother_maiden_name VARCHAR(245) NULL, old_registry_ref VARCHAR(245) NULL, requester_name VARCHAR(245) NOT NULL, requester_phone VARCHAR(20) NOT NULL, requester_email VARCHAR(190) NOT NULL, relationship VARCHAR(40) NOT NULL, id_path VARCHAR(255) NOT NULL, authorization_path VARCHAR(255) NULL, owner_id_path VARCHAR(255) NULL, fulfillment VARCHAR(20) NOT NULL, delivery_address TEXT NULL, delivery_landmark VARCHAR(255) NULL, payment_method VARCHAR(20) NOT NULL, receipt_path VARCHAR(255) NULL, payment_status VARCHAR(20) NOT NULL DEFAULT 'pending', status VARCHAR(30) NOT NULL DEFAULT 'pending', matched_record_id BIGINT UNSIGNED NULL, admin_note TEXT NULL, reviewed_by BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX(user_id,created_at), INDEX(category,status), INDEX(matched_record_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
 $pdo->exec("CREATE TABLE IF NOT EXISTS certificate_request_ids (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, request_id BIGINT UNSIGNED NOT NULL, file_path VARCHAR(255) NOT NULL, INDEX(request_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function cert_request_upload(array $file, string $prefix): string {
 // Certificate identity files have no application-imposed 10 MB cap; PHP/server limits still apply.
 if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('Document upload failed. Check PHP upload limits.');
 $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
 $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;
 if(!$ext)throw new RuntimeException('Only PDF, JPG, PNG or WEBP files are accepted.');
 $dir=__DIR__.'/../uploads/certificate_requests';if(!is_dir($dir)&&!mkdir($dir,0755,true))throw new RuntimeException('Upload directory unavailable.');
 $name=$prefix.'-'.bin2hex(random_bytes(12)).'.'.$ext;
 if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$name))throw new RuntimeException('Could not save document.');
 return 'uploads/certificate_requests/'.$name;
}