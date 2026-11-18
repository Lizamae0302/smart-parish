//config/wedding_requirements.php
<?php
// Wedding document management helpers.
function wedding_requirement_fields(): array { return ['psa_birth_certificates'=>'PSA Birth Certificates (Groom & Bride)','cenomar'=>'PSA CENOMAR','baptism_confirmation'=>'Baptism & Confirmation Certificates','pmc_certificate'=>'Pre-Marriage Counseling Certificate','marriage_document'=>'Civil Marriage License / Contract']; }
function wedding_requirement_paths(?string $value): array { if (!$value) return []; $decoded=json_decode($value,true); return is_array($decoded)?array_values(array_filter($decoded,'is_string')):[$value]; }
function wedding_requirement_review_setup(PDO $pdo): void { $pdo->exec("CREATE TABLE IF NOT EXISTS wedding_document_reviews (appointment_id BIGINT UNSIGNED NOT NULL, requirement VARCHAR(60) NOT NULL, status VARCHAR(24) NOT NULL DEFAULT 'submitted', note TEXT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY(appointment_id,requirement), FOREIGN KEY(appointment_id) REFERENCES appointments(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); }
function wedding_requirement_reviews(PDO $pdo,int $id): array { $s=$pdo->prepare('SELECT requirement,status,note FROM wedding_document_reviews WHERE appointment_id=?');$s->execute([$id]);return array_column($s->fetchAll(),null,'requirement'); }
