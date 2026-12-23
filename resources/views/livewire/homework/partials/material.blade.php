{{-- The file and the link set with a homework. The file's address is signed
     and short-lived (HomeworkService::attachmentUrl); it is never a public
     path. The chips themselves are shared with notices (x-attachment-links). --}}
<x-attachment-links :item="$item" :url="$url" :full="$full ?? false" />
