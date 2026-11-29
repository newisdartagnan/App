@extends('errors.layout')
@section('code', '403')
@section('titre', 'Accès refusé')
@section('message')
{{ $exception->getMessage() ?: 'Votre rôle ne vous permet pas d’accéder à cette page. Demandez à l’administrateur si vous pensez que c’est une erreur.' }}
@endsection
