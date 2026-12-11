<?php
/*
	A test table with the field metadata of the default list and form pages (library tests).
*/

namespace extension\ka_extensions\ka_lib_test\dbtable;

use extension\ka_extensions\QB;

class MetaItem extends \extension\ka_extensions\ADBTable {

	const TABLE_NAME = 'ka_lib_test_item';

	public function getFields() {
		return array(
			'item_id'    => array('primary_key' => true),
			'name'       => array('type' => 'text', 'required' => true, 'list' => true, 'sort' => true, 'filter' => 'like', 'link' => 'edit'),
			'status'     => array('type' => 'checkbox', 'default_value' => 1, 'list' => true, 'filter' => 'select', 'format' => 'enabled', 'title' => 'Status'),
			'date_added' => array('form' => false, 'list' => true, 'sort' => true, 'filter' => 'date_range', 'format' => 'date', 'title' => 'Date Added'),
		);
	}

	/*
		Options of the stores: store_id => name, the default store (0) first.
	*/
	public function getStoreOptions() {

		$options = array(0 => $this->_registry->get('config')->get('config_name'));

		$qb = new QB();
		$qb->select('store_id, name', 'store');
		$qb->orderBy('store_id');
		foreach ($qb->query()->rows as $row) {
			$options[$row['store_id']] = $row['name'];
		}

		return $options;
	}

	/*
		Options of the languages: language_id => name in the order of the languages.
	*/
	public function getLanguageOptions() {

		$qb = new QB();
		$qb->select('language_id, name', 'language');
		$qb->orderBy('sort_order');
		$qb->orderBy('name');

		$options = array_column($qb->query()->rows, 'name', 'language_id');

		return $options;
	}
}
