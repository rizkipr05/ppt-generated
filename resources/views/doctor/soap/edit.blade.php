<x-layouts.app title="Edit SOAP {{ $soapRecord->soap_code }}" subtitle="Perbarui data klinis SOAP sebelum diproses atau disetujui">
    @include('doctor.soap._form', [
        'soapRecord' => $soapRecord,
        'actionUrl' => route('doctor.soap.update', $soapRecord),
        'httpMethod' => 'PUT',
        'initialMethod' => 'manual',
    ])
</x-layouts.app>
