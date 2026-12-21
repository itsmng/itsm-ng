<?php

namespace tests\units;

class Session extends \GLPITestCase {

   public function testDropdownTokenBindsNestedCriteria() {
      $criteria = ['entity_restrict' => 2, 'displaywith' => ['serial'], 'condition' => []];
      $request = [
         '_idor_token' => \Session::getNewIDORToken('Computer', $criteria),
         'itemtype' => 'Computer',
         'entity_restrict' => '2',
         'page' => '2',
      ] + $criteria;
      $this->boolean(\Session::validateIDOR($request))->isTrue();
      foreach ([
         'displaywith' => ['serial', 'comment'],
         'condition' => ['extra'],
         'entity_restrict' => true,
         'itemtype' => 'Ticket',
      ] as $key => $value) {
         $this->boolean(\Session::validateIDOR([$key => $value] + $request))->isFalse();
      }
   }
}
