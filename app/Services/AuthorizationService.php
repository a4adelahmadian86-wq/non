<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

 public const PERMISSIONS=['dashboard.view','users.view','users.create','users.edit','users.delete','users.suspend','documents.view','documents.create','documents.edit','documents.delete','documents.export','projects.create','ai.use','ai.manage','ai.view','ocr.use','voice.use','voice.manage','billing.view','billing.manage','finance.view','finance.manage','support.manage','settings.manage','integrations.manage','audit.view','access.manage','organization.manage','team.view','team.manage','workflows.view','workflows.manage','reports.view','reports.users','reports.team','reports.documents','reports.workflows','reports.ai','reports.resources','system.audit','documents.share','store.manage','store.create_products','store.publish_products'];
 public function allows(?User $user,string $permission):bool {
  if(!$user||$user->is_blocked)return false;
  if($user->isAdmin())return true;

    private array $permissionIds = [];
    private array $decisionCache = [];

    public const PERMISSIONS = [
        'dashboard.view','users.view','users.create','users.edit','users.delete','users.suspend',
        'documents.view','documents.create','documents.edit','documents.delete','documents.export',
        'projects.create','ai.use','ai.manage','ai.view','ocr.use','voice.use','voice.manage',
        'billing.view','billing.manage','finance.view','finance.manage','support.manage',
        'settings.manage','integrations.manage','audit.view','access.manage','organization.manage',
        'team.view','team.manage','workflows.view','workflows.manage','reports.view','reports.users',
        'reports.team','reports.documents','reports.workflows','reports.ai','reports.resources',
        'system.audit','documents.share','store.manage','store.products.publish',
    ];

  return $this->decisionCache[$cacheKey]=$allowed;
 }
 public function syncDefaults():void {
  $labels=['dashboard.view'=>'داشبورد','users.view'=>'مشاهده کاربران','users.create'=>'ایجاد کاربر','users.edit'=>'ویرایش کاربر','users.delete'=>'حذف کاربر','users.suspend'=>'مسدودسازی','documents.view'=>'مشاهده اسناد','documents.create'=>'ایجاد سند','documents.edit'=>'ویرایش سند','documents.delete'=>'حذف سند','documents.export'=>'خروجی اسناد','projects.create'=>'ایجاد پروژه','ai.use'=>'استفاده از AI','ai.manage'=>'مدیریت AI','ai.view'=>'گزارش AI','ocr.use'=>'OCR','voice.use'=>'تایپ صوتی','voice.manage'=>'مدیریت صوت','billing.view'=>'مشاهده صورتحساب','billing.manage'=>'مدیریت صورتحساب','finance.view'=>'گزارش مالی','finance.manage'=>'مدیریت مالی','support.manage'=>'مدیریت پشتیبانی','settings.manage'=>'مدیریت تنظیمات','integrations.manage'=>'مدیریت یکپارچه‌سازی','audit.view'=>'مشاهده ممیزی','access.manage'=>'مدیریت دسترسی','organization.manage'=>'مدیریت سازمان','team.view'=>'مشاهده تیم','team.manage'=>'مدیریت تیم','workflows.view'=>'مشاهده گردش‌کار','workflows.manage'=>'مدیریت گردش‌کار','reports.view'=>'گزارش‌ها','reports.users'=>'گزارش کاربران','reports.team'=>'گزارش تیم','reports.documents'=>'گزارش اسناد','reports.workflows'=>'گزارش گردش‌کار','reports.ai'=>'گزارش AI','reports.resources'=>'گزارش منابع','system.audit'=>'نظارت سیستم','documents.share'=>'اشتراک‌گذاری','store.manage'=>'مدیریت محصولات و دوره‌ها','store.create_products'=>'ایجاد محصول و دوره','store.publish_products'=>'انتشار محصول و دوره'];
  foreach(self::PERMISSIONS as $key){Permission::firstOrCreate(['key'=>$key],['label'=>$labels[$key]??$key,'group'=>str($key)->before('.')->toString()]);}
  $all=Permission::pluck('id','key');
  $roles=['user'=>['dashboard.view','documents.view','documents.create','documents.edit','documents.delete','documents.share','documents.export','projects.create','ai.use','ocr.use','voice.use','billing.view','team.view'],'organization_manager'=>['dashboard.view','users.view','users.edit','documents.view','documents.create','documents.edit','documents.delete','documents.share','documents.export','projects.create','ai.use','ai.view','ocr.use','voice.use','billing.view','billing.manage','workflows.view','workflows.manage','support.manage','organization.manage','team.view','team.manage','reports.view','reports.users','reports.team','reports.documents','reports.ai','reports.resources'],
          'team_supervisor'=>['dashboard.view','users.view','documents.view','documents.create','documents.edit','documents.delete','documents.export','projects.create','ai.use','ai.view','ocr.use','voice.use','workflows.view','team.view','reports.team','reports.documents','documents.share'],
          'employee'=>['dashboard.view','documents.view','documents.create','documents.edit','documents.delete','documents.share','documents.export','projects.create','ai.use','ocr.use','voice.use','team.view'],
          'observer'=>['dashboard.view','documents.view','ai.use','reports.view'],
          'guest'=>['dashboard.view','documents.view']];
  foreach($roles as $role=>$perms)foreach($perms as $key)if(isset($all[$key]))RolePermission::firstOrCreate(['role'=>$role,'permission_id'=>$all[$key]]);
  $this->permissionIds=[];
  $this->decisionCache=[];
 }
}
