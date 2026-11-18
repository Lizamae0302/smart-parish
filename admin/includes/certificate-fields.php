<?php
/** Human-readable archive sections. Keys correspond to the stored booking columns. */
function certificate_sections(string $category):array {
 $common=['Appointment'=>['appointment_reference'=>'Reference number','service'=>'Booked service','appointment_date'=>'Scheduled date','start_time'=>'Start time','end_time'=>'End time','parishioner'=>'Booked by']];
 $specific=match($category){
  'baptism'=>[
   'Child information'=>['child_full_name'=>'Child’s full name','child_dob'=>'Date of birth','child_birth_place'=>'Place of birth'],
   'Parents and family'=>['father_full_name'=>'Father’s full name','mother_maiden_name'=>'Mother’s maiden name','parents_marriage_status'=>'Parents’ marriage status'],
   'Baptism and godparents'=>['baptism_type'=>'Baptism type','principal_male_godparent'=>'Principal godfather','principal_female_godparent'=>'Principal godmother','additional_godparents'=>'Additional godparents','extra_godparent_count'=>'Additional godparent count','extra_godparent_fee'=>'Additional godparent fee'],
   'Contact'=>['contact_number'=>'Contact number','contact_email'=>'Contact email']
  ],
  'marriage'=>[
   'Groom information'=>['groom_full_name'=>'Full name','groom_dob'=>'Date of birth','groom_religion_parish'=>'Religion / home parish'],
   'Bride information'=>['bride_full_name'=>'Full name','bride_dob'=>'Date of birth','bride_religion_parish'=>'Religion / home parish'],
   'Ceremony'=>['ceremony_type'=>'Ceremony type','preferred_officiant'=>'Preferred officiant','civil_requirement'=>'Civil requirement'],
   'Contact'=>['contact_number'=>'Contact number','contact_email'=>'Contact email']
  ],
  'funeral'=>[
   'Deceased information'=>['deceased_name'=>'Full name','deceased_dob'=>'Date of birth','deceased_date_of_birth'=>'Date of birth','date_of_birth'=>'Date of birth','date_of_death'=>'Date of death','death_date'=>'Date of death','deceased_age'=>'Age at death','deceased_address'=>'Home address','deceased_home_address'=>'Home address','deceased_province'=>'Province','deceased_city'=>'City / Municipality','deceased_barangay'=>'Barangay','deceased_street'=>'Purok / Street / House No.'],
   'Next of kin / requestor'=>['kin_name'=>'Full name','next_of_kin_name'=>'Full name','kin_relationship'=>'Relationship','kin_phone'=>'Contact number','kin_contact'=>'Contact number','kin_email'=>'Email'],
   'Funeral arrangements'=>['tier'=>'Funeral tier','funeral_tier'=>'Funeral tier','service_type'=>'Service type','current_location'=>'Current location / funeral home','resting_place'=>'Final resting place','final_resting_place'=>'Final resting place','transport'=>'Transportation','transportation_arrangement'=>'Transportation','burial_time'=>'Burial / procession time','priest'=>'Preferred priest','preferred_priest'=>'Preferred priest','offering'=>'Funeral offering','special_instructions'=>'Special instructions']
  ],
  'confirmation'=>['Confirmation information'=>['Confirmation notes'=>'Registry notes','Recorded by'=>'Recorded by']],
  default=>[]
 };
 return $specific+$common;
}
function certificate_display_value(mixed $value):string {
 if($value===null||$value==='')return 'Not provided';
 if(is_array($value)){
  $parts=[];foreach($value as $k=>$v){$v=certificate_display_value($v);if($v!=='Not provided')$parts[]=is_string($k)?ucwords(str_replace('_',' ',$k)).': '.$v:$v;}
  return $parts?implode('; ',$parts):'Not provided';
 }
 if(is_bool($value))return $value?'Yes':'No';
 return (string)$value;
}
function certificate_is_private_key(string $key):bool {
 return in_array($key,['id','appointment_id','created_at','updated_at','reviewed_at','reviewed_by','death_certificate','transfer_clearance','psa_birth_certificate','psa_birth_certificates','cenomar','baptism_confirmation','pmc_certificate','marriage_document','payment_receipt','receipt_path'],true)
  ||preg_match('/(?:^|_)(?:file|path|upload)(?:_|$)/i',$key)===1;
}
