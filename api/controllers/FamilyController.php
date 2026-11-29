<?php
declare(strict_types=1);

namespace App\API\Controllers;

use App\API\Modules\parent\ParentPortalManager;
use App\Database\Database;

/** Staff-session family workspace for staff members who are also parents. */
final class FamilyController extends BaseController
{
    private ?ParentPortalManager $parent = null;

    public function __construct()
    {
        parent::__construct();
        $userId=(int)($this->user['user_id']??$this->user['id']??0);
        // Identity lookup lives in the parent module (SQL placement rule).
        $parentId = ParentPortalManager::parentIdForUserId(
            Database::getInstance()->getConnection(), $userId
        );
        $this->linked = $parentId > 0;
        if ($this->linked) {
            $_SERVER['auth_user']['parent_id'] = $parentId;
            $this->parent=$this->contract('App\API\Modules\parent\ParentPortalManager');
        }
    }

    private bool $linked = false;

    private function call(string $method, array $args=[]): array
    {
        // Staff who are not parents of a learner get a clear answer, not an error.
        if (!$this->linked) {
            return $this->respond(['linked' => false], 'Your staff account is not linked to any learner in the school. If your child is enrolled here, ask the school office to link your parent profile.', 403, false);
        }
        return $this->handleApiResponse($this->parent->{$method}(...$args));
    }
    public function getDashboard($id=null,$data=[],$segments=[]){return $this->call('getDashboard');}
    public function getAdmissionApplications($id=null,$data=[],$segments=[]){return $this->call('getAdmissionApplications');}
    public function getCommunity($id=null,$data=[],$segments=[]){return $this->call('getCommunity');}
    public function getStudentFees($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentFees',[(int)$id]);}
    public function getStudentPaymentHistory($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentPaymentHistory',[(int)$id]);}
    public function getStudentStatement($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentStatement',[(int)$id]);}
    public function getFeeBalance($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getFeeBalance',[(int)$id]);}
    public function getStudentAttendance($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentAttendance',[(int)$id]);}
    public function getStudentTransport($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentTransport',[(int)$id]);}
    public function getStudentPerformance($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentPerformance',[(int)$id]);}
    public function getStudentReportCard($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getStudentReportCard',[(int)$id]);}
    public function getMessages($id=null,$data=[],$segments=[]){return $this->call('getMessages',[$id?(int)$id:null]);}
    public function postSendMessage($id=null,$data=[],$segments=[]){return $this->call('postSendMessage',[$data]);}
    public function postTransportSubscribeRequest($id=null,$data=[],$segments=[]){return $this->call('postTransportSubscribeRequest',[$data]);}
    public function getPortfolio($id=null,$data=[],$segments=[]){if(!$id)return $this->badRequest('student_id required');return $this->call('getPortfolio',[(int)$id]);}
    public function getGradingScale($id=null,$data=[],$segments=[]){return $this->call('getGradingScale');}
    public function postInitiateMpesaPayment($id=null,$data=[],$segments=[]){return $this->call('postInitiateMpesaPayment',[$data]);}
    public function postPortalPayment($id=null,$data=[],$segments=[]){return $this->call('postPortalPayment',[$data]);}
    public function postPayment($id=null,$data=[],$segments=[]){return $this->call('postPortalPayment',[$data]);}
    public function getMpesaStatus($id=null,$data=[],$segments=[]){return $this->call('getMpesaStatus',[$id]);}
}
