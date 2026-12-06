UPDATE managed_systems
SET visible = 1, version = version + 1
WHERE visible = 0
  AND slug IN ('aesthetics', 'physio', 'nutrition', 'dental', 'speech', 'occupational', 'management', 'medical');
